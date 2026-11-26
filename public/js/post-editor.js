/**
 * post-editor.js
 * Wires the Quill "image" and "video" toolbar buttons to custom modals,
 * handles the Featured Image uploader, and keeps the admin session alive
 * while someone is writing.
 *   - Image: upload a new file, or pick one already in the Gallery.
 *   - Video: paste a YouTube/Vimeo link (embeds as iframe), or upload
 *     an MP4/WebM file directly (embeds as a self-hosted <video> tag).
 *
 * Used by app/views/admin/posts/create.php and edit.php.
 * Requires window.URLROOT to be set before this file loads.
 * Call initPostMediaTools(quill) once your Quill instance exists.
 */

// ── Custom Blot: self-hosted <video> tag ───────────────────────
(function registerVideoFileBlot() {
    const BlockEmbed = Quill.import('blots/block/embed');

    class VideoFileBlot extends BlockEmbed {
        static create(url) {
            const node = super.create();
            node.setAttribute('src', url);
            node.setAttribute('controls', true);
            node.setAttribute('class', 'post-content-video');
            return node;
        }
        static value(node) {
            return node.getAttribute('src');
        }
    }
    VideoFileBlot.blotName = 'videoFile';
    VideoFileBlot.tagName  = 'video';

    Quill.register(VideoFileBlot);
})();

/**
 * POST a FormData object to the server and resolve with the parsed JSON.
 * Rejects with an Error whose message is safe to show to the person —
 * including when the server answers with something that isn't JSON
 * (an expired session, an oversized file, a server error…).
 */
function sendForm(url, formData) {
    return fetch(url, {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin'
    }).then(function (res) {
        return res.text().then(function (text) {
            let data = null;
            try { data = JSON.parse(text); } catch (e) { /* not JSON */ }

            if (data && data.error) {
                throw new Error(data.error);
            }
            if (!res.ok || !data) {
                throw new Error('The server sent an unexpected reply (code ' + res.status + '). Reload the page and try again.');
            }
            return data;
        });
    }, function () {
        throw new Error('Could not reach the server. Check your internet connection and try again.');
    });
}

function initPostMediaTools(quill) {
    const overlay    = document.getElementById('mediaModalOverlay');
    const imageModal = document.getElementById('imageModal');
    const videoModal = document.getElementById('videoModal');
    const csrfToken  = document.querySelector('#postForm input[name="csrf_token"]').value;

    let savedRange = null; // where the cursor was when the modal opened

    function openModal(modal) {
        savedRange = quill.getSelection(true);
        overlay.classList.add('is-visible');
        modal.classList.add('is-visible');
    }

    function closeModals() {
        overlay.classList.remove('is-visible');
        imageModal.classList.remove('is-visible');
        videoModal.classList.remove('is-visible');
    }

    overlay.addEventListener('click', closeModals);
    document.querySelectorAll('[data-close-modal]').forEach(function (btn) {
        btn.addEventListener('click', closeModals);
    });

    // Tab switching inside each modal
    document.querySelectorAll('.editor-modal').forEach(function (modal) {
        modal.querySelectorAll('.editor-modal__tab').forEach(function (tab) {
            tab.addEventListener('click', function () {
                modal.querySelectorAll('.editor-modal__tab').forEach(t => t.classList.remove('is-active'));
                modal.querySelectorAll('.editor-modal__pane').forEach(p => p.classList.remove('is-active'));
                tab.classList.add('is-active');
                modal.querySelector('[data-pane="' + tab.dataset.tab + '"]').classList.add('is-active');
            });
        });
    });

    function insertAtSavedRange(format, value, defaultAlt) {
        const index = savedRange ? savedRange.index : quill.getLength();
        quill.insertEmbed(index, format, value, 'user');

        // Images need alt text: it is what Google image search and screen
        // readers use. Quill has no field for it, so ask here.
        if (format === 'image') {
            const alt = window.prompt(
                'Describe this image in a few words (helps Google and visually impaired readers):',
                defaultAlt || ''
            );
            if (alt && alt.trim()) {
                quill.formatText(index, 1, 'alt', alt.trim(), 'user');
            }
        }

        quill.setSelection(index + 1, 0, 'user');
        closeModals();
    }

    // ── Toolbar buttons open the modals instead of Quill's default ──
    quill.getModule('toolbar').addHandler('image', function () {
        document.getElementById('imageUploadError').textContent = '';
        openModal(imageModal);
        loadGalleryPicker();
    });

    quill.getModule('toolbar').addHandler('video', function () {
        document.getElementById('videoEmbedError').textContent = '';
        document.getElementById('videoUploadError').textContent = '';
        openModal(videoModal);
    });

    // ── Image: upload new file ──────────────────────────────────
    document.getElementById('imageUploadInput').addEventListener('change', function () {
        const file = this.files[0];
        if (!file) return;

        const input   = this;
        const errorEl = document.getElementById('imageUploadError');
        errorEl.textContent = 'Uploading…';

        const formData = new FormData();
        formData.append('image', file);
        formData.append('csrf_token', csrfToken);

        sendForm(window.URLROOT + '/admin/uploadposteditorimage', formData)
            .then(function (data) {
                errorEl.textContent = '';
                insertAtSavedRange('image', data.url, '');
            })
            .catch(function (err) { errorEl.textContent = err.message; })
            .finally(function () { input.value = ''; });
    });

    // ── Image: choose from Gallery ───────────────────────────────
    let galleryLoaded = false;
    function loadGalleryPicker() {
        if (galleryLoaded) return;
        const grid = document.getElementById('galleryPickerGrid');

        fetch(window.URLROOT + '/admin/galleryjson', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        })
            .then(res => res.json())
            .then(images => {
                if (!Array.isArray(images) || !images.length) {
                    grid.innerHTML = '<p class="form-hint">No gallery images yet.</p>';
                    return;
                }
                grid.innerHTML = '';
                images.forEach(function (img) {
                    const item  = document.createElement('button');
                    const thumb = document.createElement('img');
                    item.type = 'button';
                    item.className = 'editor-modal__gallery-item';
                    thumb.src = img.url;
                    thumb.alt = img.caption || '';
                    thumb.loading = 'lazy';
                    item.appendChild(thumb);
                    item.addEventListener('click', function () {
                        insertAtSavedRange('image', img.url, img.caption || '');
                    });
                    grid.appendChild(item);
                });
                galleryLoaded = true;
            })
            .catch(() => {
                grid.innerHTML = '<p class="form-hint">Could not load gallery images.</p>';
            });
    }

    // ── Video: embed link (YouTube/Vimeo) ────────────────────────
    document.getElementById('videoEmbedSubmit').addEventListener('click', function () {
        const input    = document.getElementById('videoEmbedInput');
        const errorEl  = document.getElementById('videoEmbedError');
        const embedUrl = getEmbedUrl(input.value.trim());

        if (!embedUrl) {
            errorEl.textContent = 'Enter a valid YouTube or Vimeo link.';
            return;
        }

        insertAtSavedRange('video', embedUrl);
        input.value = '';
    });

    function getEmbedUrl(url) {
        let m = url.match(/(?:youtube\.com\/watch\?v=|youtu\.be\/|youtube\.com\/embed\/)([a-zA-Z0-9_-]{11})/);
        if (m) return 'https://www.youtube.com/embed/' + m[1];

        m = url.match(/vimeo\.com\/(\d+)/);
        if (m) return 'https://player.vimeo.com/video/' + m[1];

        return null;
    }

    // ── Video: upload file ────────────────────────────────────────
    document.getElementById('videoUploadInput').addEventListener('change', function () {
        const file = this.files[0];
        if (!file) return;

        const input   = this;
        const errorEl = document.getElementById('videoUploadError');
        errorEl.textContent = 'Uploading…';

        const formData = new FormData();
        formData.append('video', file);
        formData.append('csrf_token', csrfToken);

        sendForm(window.URLROOT + '/admin/uploadpostvideo', formData)
            .then(function (data) {
                errorEl.textContent = '';
                insertAtSavedRange('videoFile', data.url);
            })
            .catch(function (err) { errorEl.textContent = err.message; })
            .finally(function () { input.value = ''; });
    });

    initFeaturedImage(csrfToken);
    initKeepAlive(quill);
}

// ── Featured Image: upload button + live preview ───────────────
function initFeaturedImage(csrfToken) {
    const fileInput = document.getElementById('featuredImageFile');
    const nameInput = document.getElementById('featured_image');
    const preview   = document.getElementById('featuredImagePreview');
    const messageEl = document.getElementById('featuredImageMessage');
    if (!fileInput || !nameInput || !preview || !messageEl) return;

    function showPreview() {
        const name = nameInput.value.trim();
        messageEl.textContent = '';
        if (!name) {
            preview.style.display = 'none';
            preview.removeAttribute('src');
            return;
        }
        preview.style.display = 'block';
        preview.src = window.URLROOT + '/images/posts/' + encodeURI(name);
    }

    preview.addEventListener('error', function () {
        preview.style.display = 'none';
        messageEl.textContent = 'No picture found with that file name. Use the Upload button, or check the spelling.';
    });
    preview.addEventListener('load', function () {
        messageEl.textContent = '';
    });

    nameInput.addEventListener('change', showPreview);

    fileInput.addEventListener('change', function () {
        const file = this.files[0];
        if (!file) return;

        const input = this;
        messageEl.textContent = 'Uploading…';

        const formData = new FormData();
        formData.append('image', file);
        formData.append('csrf_token', csrfToken);

        sendForm(window.URLROOT + '/admin/uploadfeaturedimage', formData)
            .then(function (data) {
                nameInput.value = data.filename;
                showPreview();
            })
            .catch(function (err) { messageEl.textContent = err.message; })
            .finally(function () { input.value = ''; });
    });

    showPreview();
}

// ── Keep the login alive while someone is actively writing ─────
function initKeepAlive(quill) {
    const form = document.getElementById('postForm');
    let lastActivity = Date.now();
    let warned = false;

    function touch() { lastActivity = Date.now(); }
    quill.on('text-change', touch);
    ['keydown', 'input', 'click'].forEach(function (ev) {
        form.addEventListener(ev, touch);
    });

    function warnExpired() {
        if (warned) return;
        warned = true;
        const bar = document.createElement('div');
        bar.className = 'flash flash--error';
        bar.textContent = '⚠️ Your login session has expired. Copy your text somewhere safe, then reload this page and log in again.';
        form.parentNode.insertBefore(bar, form);
    }

    setInterval(function () {
        // Only keep the session alive while the person is really working.
        if (Date.now() - lastActivity > 20 * 60 * 1000) return;

        fetch(window.URLROOT + '/admin/keepalive', {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin'
        }).then(function (res) {
            if (res.status === 401 || res.redirected) warnExpired();
        }).catch(function () { /* offline: try again next time */ });
    }, 4 * 60 * 1000);
}