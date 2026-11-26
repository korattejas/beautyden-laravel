$(function () {
    $.ajaxSetup({
        headers: {
            "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
        },
    });

    let pond = null;
    let thumbnailPond = null;

    if (typeof FilePond !== "undefined") {
        if (typeof FilePondPluginImagePreview !== "undefined") {
            FilePond.registerPlugin(FilePondPluginImagePreview);
        }

        if (
            typeof is_one_image_and_multiple_image_status !== "undefined" &&
            is_one_image_and_multiple_image_status === "is_one_image"
        ) {
            const imageInputElement = document.querySelector('input[name="icon"]');
            if (imageInputElement) {
                pond = FilePond.create(imageInputElement, {
                    allowMultiple: false,
                    instantUpload: false,
                    allowProcess: false,
                });
            }

            const thumbnailInputElement = document.querySelector(
                'input[name="thumbnail_image_path"]'
            );
            if (thumbnailInputElement) {
                thumbnailPond = FilePond.create(thumbnailInputElement, {
                    allowMultiple: false,
                    instantUpload: false,
                    allowProcess: false,
                });
            }
        } else {
            const imageInputElement = document.querySelector(
                'input[name="photos[]"]'
            );
            const thumbnailInputElement = document.querySelector(
                'input[name="thumbnail_image_path[]"]'
            );

            if (imageInputElement) {
                pond = FilePond.create(imageInputElement, {
                    allowMultiple: true,
                    instantUpload: false,
                    allowProcess: false,
                });
            }

            if (thumbnailInputElement) {
                thumbnailPond = FilePond.create(thumbnailInputElement, {
                    allowMultiple: true,
                    instantUpload: false,
                    allowProcess: false,
                });
            }
        }
    }

    let $addPoseImagesForm = $("#addEditForm");
    $addPoseImagesForm.on("submit", function (e) {
        e.preventDefault();
        $addPoseImagesForm.parsley().validate();
        if ($addPoseImagesForm.parsley().isValid()) {
            loaderView();
            let formData = new FormData($addPoseImagesForm[0]);

            if (
                typeof is_one_image_and_multiple_image_status !== "undefined" &&
                is_one_image_and_multiple_image_status == "is_one_image"
            ) {
                if (pond && pond.getFiles().length > 0) {
                    formData.append("icon", pond.getFiles()[0].file);
                }
                if (thumbnailPond) {
                    if (thumbnailPond.getFiles().length > 0) {
                        formData.append(
                            "thumbnail_image_path",
                            thumbnailPond.getFiles()[0].file
                        );
                    }
                }
            } else {
                if (pond) {
                    pond.getFiles().forEach((file) => {
                        formData.append("photos[]", file.file);
                    });
                }

                if (thumbnailPond) {
                    thumbnailPond.getFiles().forEach((file) => {
                        formData.append("thumbnail_image_path[]", file.file);
                    });
                }
            }

            axios
                .post(APP_URL + "/" + form_url, formData)
                .then(function (response) {
                    if ($("#form-method").val() === "add") {
                        $addPoseImagesForm[0].reset();
                        if (pond) {
                            pond.removeFiles();
                        }
                        if (thumbnailPond) {
                            thumbnailPond.removeFiles();
                        }
                    }
                    setTimeout(function () {
                        window.location.href = APP_URL + "/" + redirect_url;
                        loaderHide();
                    }, 1000);
                    notificationToast(response.data.message, "success");
                })
                .catch(function (error) {
                    let msg = "Something went wrong. Please check file size or connection.";
                    if (error.response && error.response.data && error.response.data.message) {
                        msg = error.response.data.message;
                    }
                    notificationToast(msg, "warning");
                    loaderHide();
                });
        }
    });
    integerOnly();
});
