var GoogleStorageModule = {};
GoogleStorageModule.Client = {
    signedURL: '',
    contentType: '',
    getSignedURLAjax: '',
    saveRecordURLAjax: '',
    downloadLinks: [],
    form: [],
    fields: [],
    // field -> {path: ticket}. The server signs a ticket for every upload; only ticketed files can be saved.
    uploaded: {},
    uploadToken: '',
    canUpload: false,
    isSurvey: false,
    isLinkDisabled: false,
    isAutoSaveDisabled: false,
    decode_object: function (obj) {
        try {
            // parse text to json object
            var parsedObj = obj;
            if (typeof obj === 'string') {
                var temp = obj.replace(/&quot;/g, '"').replace(/[\n\r\t\s]+/g, ' ')
                parsedObj = JSON.parse(temp);
            }

            for (key in parsedObj) {
                if (typeof parsedObj[key] === 'object') {
                    parsedObj[key] = GoogleStorageModule.Client.decode_object(parsedObj[key])
                } else {
                    // ignore boolean because changing them to string will cause error.
                    if (typeof parsedObj[key] != 'boolean') {
                        parsedObj[key] = GoogleStorageModule.Client.decode_string(parsedObj[key])
                    }
                }
            }
            return parsedObj
        } catch (error) {
            console.error(error);
            alert(error)
            // expected output: ReferenceError: nonExistentFunction is not defined
            // Note - error messages will vary depending on browser
        }
    },
    decode_string: function (input) {
        var txt = document.createElement("textarea");
        txt.innerHTML = input;
        return txt.value;
    },
    // Add paths to the field's value. Save responses can arrive out of order, so never replace what is there.
    mergePaths: function (field, value) {
        var $input = jQuery("input[name=" + field + "]");
        var paths = (($input.val() || '') + ',' + (value || '')).split(',').filter(function (p, i, all) {
            return p !== '' && all.indexOf(p) === i;
        });
        $input.val(paths.join(','));
    },
    // Drop a path the server rejected so it is not left in the field and saved on a normal submit.
    removePath: function (field, value) {
        var $input = jQuery("input[name=" + field + "]");
        var paths = ($input.val() || '').split(',').filter(function (p) {
            return p !== '' && p !== value;
        });
        $input.val(paths.join(','));
    },
    esc: function (text) {
        return $('<div>').text(text).html().replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    },
    showError: function (request) {
        var message = 'The request could not be completed. Please try again.';
        try {
            message = GoogleStorageModule.Client.decode_object(request.responseText).message || message;
        } catch (e) {
        }
        alert(message);
    },
    init: function () {

        // test builder
        GoogleStorageModule.Client.removeAutoParam()
        // with ajax disable all submit buttons till ajax is completed
        jQuery(document).on({
            ajaxStop: function () {
                $(".btn-primaryrc").removeAttr('disabled')
            },
            ajaxStart: function () {
                $(".btn-primaryrc").attr('disabled', 'disabled')
            }
        });

        GoogleStorageModule.Client.processFields();
        $(".google-storage-field").on('change', function () {
            var files = $(this).prop("files")
            var field = $(this).data('field')
            GoogleStorageModule.Client.form = $(this).parents('form:first');
            for (var i = 0; i < files.length; i++) {
                GoogleStorageModule.Client.getSignedURL(files[i].type, files[i].name, field, files[i])
            }

            //GoogleStorageModule.Client.getSignedURL(file[0].type, file[0].name, field)
        });


        $(document).on('click', '.get-download-link', function () {
            var fieldName = $(this).data('field-name')
            var fileName = $(this).data('file-name')
            var id = $(this).data('file-id')
            GoogleStorageModule.Client.getDownloadSignedURL(fieldName, fileName, id)
        })
    },
    // we want to remove this param so after on save record in saves to correct record id.
    removeAutoParam: function () {
        let url = new URL(window.location.href);
        var temp = url
        temp = temp.toString().replace('&auto=1', '');
        window.history.pushState({path: temp}, '', temp);

    },
    saveRecord: function (path, field) {
        $.ajax({
            // Your server script to process the upload
            url: GoogleStorageModule.Client.saveRecordURLAjax,
            type: 'POST',

            // Form data
            data: {
                'upload_token': GoogleStorageModule.Client.uploadToken,
                'field_name': field,
                'path': path,
                'ticket': GoogleStorageModule.Client.uploaded[field][path]
            },
            success: function (temp) {
                var response = GoogleStorageModule.Client.decode_object(temp)
                if (response.status === 'success') {
                    GoogleStorageModule.Client.downloadLinks = response.links
                    GoogleStorageModule.Client.mergePaths(field, response.value);
                    GoogleStorageModule.Client.processFields(path, field);

                    // change few parameter to let redcap save existing record
                    record_exists = 1;
                    $('input[name ="hidden_edit_flag"]').val(1);

                }
            },
            complete: function () {
                $(".btn-primaryrc").removeAttr('disabled')
            },
            error: function (request) {
                // The server refused this path (e.g. the folder settings changed). Take it back out of the
                // field so a later form submit cannot save a path that downloads will reject.
                GoogleStorageModule.Client.removePath(field, path);
                GoogleStorageModule.Client.showError(request);
            }
        });
    },
    processFields: function (path, field) {
        for (var prop in GoogleStorageModule.Client.fields) {
            // after an upload, only refresh the field it belongs to
            if (path !== undefined && prop !== field) {
                continue;
            }
            $elem = jQuery("input[name=" + prop + "]").attr('type', 'hidden');
            var files = GoogleStorageModule.Client.downloadLinks[prop];

            if ($elem.val() !== '' || (files != undefined)) {

                if (path === undefined) {
                    var $links = $('<div id="' + prop + '-links"></div>')
                    for (var file in files) {
                        // if download links are disable
                        // if (files[file] != '') {
                        //     $links.append('<div id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '"><a class="google-storage-link" target="_blank" href="' + files[file] + '">' + file + '</a><br></div>')
                        // } else {
                        //     $links.append('<div id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '"><div class="file-name" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '">' + file + '</div> <a  data-field-name="' + prop + '" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '" data-file-name="' + file + '" class="get-download-link btn btn-primary btn-sm" href="#">Get Download Link</a><br></div>')
                        // }
                        if (GoogleStorageModule.Client.isLinkDisabled) {
                            $links.append('<div id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '"><div class="file-name" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '">' + GoogleStorageModule.Client.esc(file) + '</div></div>')
                        } else {
                            $links.append('<div id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '"><div class="file-name" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '">' + GoogleStorageModule.Client.esc(file) + '</div> <a  data-field-name="' + prop + '" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(file) + '" data-file-name="' + GoogleStorageModule.Client.esc(file) + '" class="get-download-link btn btn-primary btn-sm" href="#">Get Download Link</a><br></div>')
                        }

                    }
                    $links.insertAfter($elem);
                    // if path is defined this mean the function was called after upload is complete. then we need to replace only the progress bar that completed.
                } else {
                    // if download links are disable
                    if (files !== undefined && files[path]) {
                        $("#" + GoogleStorageModule.Client.convertPathToASCII(path)).html('<a class="google-storage-link" target="_blank" href="' + files[path] + '">' + GoogleStorageModule.Client.esc(path) + '</a><br>')
                    } else {
                        if (GoogleStorageModule.Client.isLinkDisabled) {
                            $("#" + GoogleStorageModule.Client.convertPathToASCII(path)).html('<div class="file-name" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(path) + '">' + GoogleStorageModule.Client.esc(path) + '</div><br>')
                        } else {
                            $("#" + GoogleStorageModule.Client.convertPathToASCII(path)).html('<div class="file-name" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(path) + '">' + GoogleStorageModule.Client.esc(path) + '</div><a  data-field-name="' + prop + '" data-file-id="' + GoogleStorageModule.Client.convertPathToASCII(path) + '" data-file-name="' + GoogleStorageModule.Client.esc(path) + '" class="get-download-link btn btn-primary btn-sm" href="#">Get Download Link</a><br>')
                        }
                    }
                }
            }
            // only add form in the first time.
            if (path === undefined && GoogleStorageModule.Client.canUpload) {
                $('<form class="google-storage-form" enctype="multipart/form-data"><input multiple class="google-storage-field" data-field="' + prop + '" type="file"/></form>').insertAfter($elem)
            }

            if (path !== undefined) {
                GoogleStorageModule.Client.uploadDialog(path)
            }
        }
    },
    uploadDialog: function (path) {
        $("#uploaded-file-name").text(path);
        $('#upload-dialog').dialog({
            bgiframe: true, modal: true, width: 400, position: ['center', 20],
            open: function () {
                fitDialog(this);
            },
            buttons: {
                Close: function () {
                    $(this).dialog('close');
                }
            }
        });
    },
    getDownloadSignedURL: function (field_name, file_name, id) {
        $.ajax({
            // Your server script to process the upload
            url: GoogleStorageModule.Client.getSignedURLAjax,
            type: 'POST',

            // Form data
            data: {
                'upload_token': GoogleStorageModule.Client.uploadToken,
                'file_name': file_name,
                'field_name': field_name,
                'ticket': (GoogleStorageModule.Client.uploaded[field_name] || {})[file_name],
                'action': 'download'
            },
            success: function (temp) {
                var response = GoogleStorageModule.Client.decode_object(temp)
                if (response.status === 'success') {
                    $("#" + id).empty().append($('<a target="_blank">').attr('href', response.link).text(file_name))
                }
            },
            error: function (request) {
                GoogleStorageModule.Client.showError(request);
            }
        });
    },
    getSignedURL: function (type, name, field, file) {
        $.ajax({
            // Your server script to process the upload
            url: GoogleStorageModule.Client.getSignedURLAjax,
            type: 'POST',

            // Form data
            data: {
                'upload_token': GoogleStorageModule.Client.uploadToken,
                'content_type': type,
                'file_name': name,
                'field_name': field,
                'action': 'upload'
            },
            success: function (temp) {
                var response = GoogleStorageModule.Client.decode_object(temp)
                if (response.status === 'success') {
                    GoogleStorageModule.Client.uploadFile(response.url, response.content_type, file, response.path, field, response.ticket)
                }
            },
            error: function (request) {
                GoogleStorageModule.Client.showError(request);
            }
        });
    },
    convertPathToASCII: function (path) {
        // element id: one per path (a sum of the character codes collides for similar names)
        return 'gs-' + path
            .split('')
            .map(x => x.charCodeAt(0).toString(16))
            .join('-');
    },
    uploadFile: function (url, type, file, path, field, ticket) {

        $.ajax({
            // Your server script to process the upload
            url: url,
            type: 'PUT',

            // Form data
            data: file,

            // Tell jQuery not to process data or worry about content-type
            // You *must* include these options!
            processData: false,
            contentType: false,
            cache: false,
            "headers": {
                "Access-Control-Allow-Origin": "*",
                "Content-Type": type,
            },

            beforeSend: function () {
                if ($('#' + GoogleStorageModule.Client.convertPathToASCII(path)).length) {
                    $('#' + GoogleStorageModule.Client.convertPathToASCII(path)).html('<progress data-name="' + GoogleStorageModule.Client.esc(file.name) + '"></progress>' + GoogleStorageModule.Client.esc(file.name) + '<span data-name="' + GoogleStorageModule.Client.esc(file.name) + '"> <i class="fas fa-window-close"></i></span><br></div>')
                } else {
                    $('<div id="' + GoogleStorageModule.Client.convertPathToASCII(path) + '"><progress data-name="' + GoogleStorageModule.Client.esc(file.name) + '"></progress>' + GoogleStorageModule.Client.esc(file.name) + '<span data-name="' + GoogleStorageModule.Client.esc(file.name) + '"> <i class="fas fa-window-close"></i></span><br></div>').insertAfter(GoogleStorageModule.Client.form);
                }
            },
            complete: function (xhr, status) {
                if (status == 'success') {
                    GoogleStorageModule.Client.uploaded[field] = GoogleStorageModule.Client.uploaded[field] || {};
                    GoogleStorageModule.Client.uploaded[field][path] = ticket;
                    // Add to the value in case the user submits the form; never drop what is already stored.
                    GoogleStorageModule.Client.mergePaths(field, path);

                    // do not save for surveys
                    if (GoogleStorageModule.Client.isAutoSaveDisabled == false) {
                        GoogleStorageModule.Client.saveRecord(path, field);
                    } else {
                        GoogleStorageModule.Client.processFields(path, field);
                    }

                }

            },
            // Custom XMLHttpRequest
            xhr: function () {
                var myXhr = $.ajaxSettings.xhr();
                if (myXhr.upload) {
                    // For handling the progress of the upload
                    myXhr.upload.addEventListener('progress', function (e) {
                        if (e.lengthComputable) {
                            $('progress[data-name="' + file.name + '"]').attr({
                                value: e.loaded,
                                max: e.total,
                            });
                        }
                    }, false);

                    myXhr.upload.addEventListener('abort', function (e) {
                        console.log(e)
                    }, false);
                }

                var _cancel = $('span[data-name="' + file.name + '"]');

                _cancel.on('click', function () {
                    if (confirm('Are you sure you want to cancel upload for ' + file.name + '?')) {
                        myXhr.abort();
                        $('#' + GoogleStorageModule.Client.convertPathToASCII(path)).html('')
                    }
                })

                return myXhr;
            }
        });
    }
}