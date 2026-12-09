(() => {
    const dialog = document.getElementById('photoCropDialog');
    const canvas = document.getElementById('photoCropCanvas');
    if (!dialog || !canvas) return;

    const context = canvas.getContext('2d');
    const zoomInput = document.getElementById('photoCropZoom');
    const errorBox = document.getElementById('photoCropError');
    const applyButton = document.getElementById('photoCropApply');
    const cancelButton = document.getElementById('photoCropCancel');
    const size = canvas.width;
    let activeInput = null;
    let image = null;
    let sourceUrl = null;
    let zoom = 1;
    let fitScale = 1;
    let offsetX = 0;
    let offsetY = 0;
    let dragging = false;
    let dragStart = null;

    function setOffsetsToCover() {
        const width = image.width * fitScale * zoom;
        const height = image.height * fitScale * zoom;
        offsetX = Math.min(0, Math.max(size - width, offsetX));
        offsetY = Math.min(0, Math.max(size - height, offsetY));
    }

    function draw() {
        if (!image) return;
        const width = image.width * fitScale * zoom;
        const height = image.height * fitScale * zoom;
        setOffsetsToCover();
        context.clearRect(0, 0, size, size);
        context.fillStyle = '#111827';
        context.fillRect(0, 0, size, size);
        context.drawImage(image, offsetX, offsetY, width, height);
        context.strokeStyle = 'rgba(255,255,255,.9)';
        context.lineWidth = 2;
        context.strokeRect(1, 1, size - 2, size - 2);
    }

    function releaseSource() {
        if (sourceUrl) URL.revokeObjectURL(sourceUrl);
        sourceUrl = null;
        image = null;
        activeInput = null;
        dragging = false;
        dragStart = null;
    }

    function restorePreview(input) {
        const preview = document.getElementById(input.dataset.previewId);
        if (!preview) return;
        const previewUrl = preview.dataset.objectUrl;
        if (previewUrl) URL.revokeObjectURL(previewUrl);
        delete preview.dataset.objectUrl;
        const original = input.dataset.originalPreview || '';
        if (original) {
            preview.setAttribute('src', original);
            preview.style.display = 'block';
        } else {
            preview.removeAttribute('src');
            preview.style.display = 'none';
        }
    }

    function rememberOriginalPreview(input) {
        if (input.dataset.originalPreview !== undefined) return;
        const preview = document.getElementById(input.dataset.previewId);
        input.dataset.originalPreview = preview ? (preview.getAttribute('src') || '') : '';
    }

    function abandonCrop() {
        const input = activeInput;
        if (input) {
            input.value = '';
            input.dataset.cropReady = '';
            restorePreview(input);
        }
        if (dialog.open) dialog.close();
        releaseSource();
    }

    function setZoom(nextZoom) {
        const oldWidth = image.width * fitScale * zoom;
        const oldHeight = image.height * fitScale * zoom;
        const relativeX = (size / 2 - offsetX) / oldWidth;
        const relativeY = (size / 2 - offsetY) / oldHeight;
        zoom = nextZoom;
        const newWidth = image.width * fitScale * zoom;
        const newHeight = image.height * fitScale * zoom;
        offsetX = size / 2 - relativeX * newWidth;
        offsetY = size / 2 - relativeY * newHeight;
        draw();
    }

    function showCropper(input, file) {
        if (typeof dialog.showModal !== 'function') {
            alert('Photo cropping is not supported by this browser. Please use a recent browser.');
            input.value = '';
            restorePreview(input);
            return;
        }
        activeInput = input;
        input.dataset.cropReady = '';
        rememberOriginalPreview(input);
        errorBox.textContent = '';
        zoom = 1;
        zoomInput.value = '1';
        sourceUrl = URL.createObjectURL(file);
        image = new Image();
        image.onload = () => {
            fitScale = size / Math.min(image.width, image.height);
            offsetX = (size - image.width * fitScale) / 2;
            offsetY = (size - image.height * fitScale) / 2;
            draw();
            dialog.showModal();
        };
        image.onerror = () => {
            alert('This image could not be opened. Please choose a valid JPG, PNG or WebP photo.');
            input.value = '';
            restorePreview(input);
            releaseSource();
        };
        image.src = sourceUrl;
    }

    function canvasBlob(targetCanvas, quality) {
        return new Promise(resolve => targetCanvas.toBlob(resolve, 'image/jpeg', quality));
    }

    async function makeCroppedFile() {
        const outputSizes = [720, 600, 480];
        const qualities = [0.9, 0.82, 0.74];
        for (const outputSize of outputSizes) {
            const output = document.createElement('canvas');
            output.width = outputSize;
            output.height = outputSize;
            const outputContext = output.getContext('2d');
            const factor = outputSize / size;
            outputContext.fillStyle = '#fff';
            outputContext.fillRect(0, 0, outputSize, outputSize);
            outputContext.drawImage(
                image,
                offsetX * factor,
                offsetY * factor,
                image.width * fitScale * zoom * factor,
                image.height * fitScale * zoom * factor
            );
            for (const quality of qualities) {
                const blob = await canvasBlob(output, quality);
                if (blob && blob.size <= 1_900_000) {
                    return new File([blob], 'candidate-photo.jpg', {
                        type: 'image/jpeg',
                        lastModified: Date.now()
                    });
                }
            }
        }
        throw new Error('Could not compress this crop below the 2 MB limit. Try a different photo.');
    }

    applyButton.addEventListener('click', async () => {
        if (!image || !activeInput) return;
        applyButton.disabled = true;
        errorBox.textContent = '';
        try {
            const croppedFile = await makeCroppedFile();
            const transfer = new DataTransfer();
            transfer.items.add(croppedFile);
            activeInput.files = transfer.files;
            activeInput.dataset.cropReady = 'true';

            const preview = document.getElementById(activeInput.dataset.previewId);
            if (preview) {
                if (preview.dataset.objectUrl) URL.revokeObjectURL(preview.dataset.objectUrl);
                const previewUrl = URL.createObjectURL(croppedFile);
                preview.dataset.objectUrl = previewUrl;
                preview.src = previewUrl;
                preview.style.display = 'block';
            }
            dialog.close();
            releaseSource();
        } catch (error) {
            errorBox.textContent = error.message || 'The crop could not be saved. Please try again.';
        } finally {
            applyButton.disabled = false;
        }
    });

    cancelButton.addEventListener('click', abandonCrop);
    dialog.addEventListener('cancel', event => {
        event.preventDefault();
        abandonCrop();
    });
    zoomInput.addEventListener('input', () => {
        if (image) setZoom(parseFloat(zoomInput.value));
    });

    canvas.addEventListener('pointerdown', event => {
        if (!image) return;
        dragging = true;
        dragStart = {
            x: event.clientX,
            y: event.clientY,
            offsetX,
            offsetY,
            rect: canvas.getBoundingClientRect()
        };
        canvas.setPointerCapture(event.pointerId);
    });
    canvas.addEventListener('pointermove', event => {
        if (!dragging || !dragStart) return;
        offsetX = dragStart.offsetX + (event.clientX - dragStart.x) * (size / dragStart.rect.width);
        offsetY = dragStart.offsetY + (event.clientY - dragStart.y) * (size / dragStart.rect.height);
        draw();
    });
    canvas.addEventListener('pointerup', () => { dragging = false; });
    canvas.addEventListener('pointercancel', () => { dragging = false; });

    document.querySelectorAll('.candidate-photo-input').forEach(input => {
        input.addEventListener('change', () => {
            const file = input.files && input.files[0];
            if (!file) return;
            rememberOriginalPreview(input);
            const supported = ['image/jpeg', 'image/png', 'image/webp'];
            if (!supported.includes(file.type)) {
                alert('Choose a JPG, PNG or WebP image.');
                input.value = '';
                restorePreview(input);
                return;
            }
            if (file.size > 15 * 1024 * 1024) {
                alert('Choose an image smaller than 15 MB. The saved crop will be compressed to under 2 MB.');
                input.value = '';
                restorePreview(input);
                return;
            }
            showCropper(input, file);
        });
    });

    window.addEventListener('beforeunload', () => {
        document.querySelectorAll('.photo-preview[data-object-url]').forEach(preview => {
            URL.revokeObjectURL(preview.dataset.objectUrl);
        });
    });
})();
