@props([
    'name',
    'id' => null,
    'value' => '',
    'rows' => 4,
    'placeholder' => '',
    'required' => false,
    'toolbar' => 'standard',
    'lazy' => false,
    'uploadUrl' => null,
    'noteId' => null,
])

@php $editorId = $id ?? $name; @endphp

<textarea
    name="{{ $name }}"
    id="{{ $editorId }}"
    class="form-control {{ $lazy ? 'markdown-editor-lazy' : 'markdown-editor-target' }} {{ $errors->has($name) ? 'is-invalid' : '' }}"
    rows="{{ $rows }}"
    placeholder="{{ $placeholder }}"
    {{ $required ? 'required' : '' }}
    data-toolbar="{{ $toolbar }}"
    @if($uploadUrl) data-upload-url="{{ $uploadUrl }}" @endif
    @if($noteId) data-note-id="{{ $noteId }}" @endif
>{{ old($name, $value) }}</textarea>

@error($name)
    <div class="invalid-feedback">{{ $message }}</div>
@enderror

@once
@push('styles')
<link rel="stylesheet" href="{{ asset('js/vendor/easymde-2.18.0/easymde.min.css') }}"
      integrity="sha384-uqD/OYCNfagd1EgXMgl5QedTD5K+B3e9b8GYo/41t7+Serf7CBxvl+tU1gHd+qd1" crossorigin="anonymous">
<style>
.EasyMDEContainer .CodeMirror {
    border: 1px solid #d1d5db;
    border-radius: 0 0 8px 8px;
    font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
    font-size: 0.875rem;
    color: var(--text-body, #374151);
}
.EasyMDEContainer .CodeMirror-focused {
    border-color: var(--primary-light, #234179);
    box-shadow: 0 0 0 3px rgba(26, 54, 93, 0.12);
}
.EasyMDEContainer .editor-toolbar {
    border: 1px solid #d1d5db;
    border-bottom: none;
    border-radius: 8px 8px 0 0;
    background: #f8f9fa;
}
.EasyMDEContainer .editor-toolbar button {
    font-size: 1rem;
    line-height: 1;
    width: auto;
    height: auto;
    padding: 4px 6px;
}
.EasyMDEContainer .editor-toolbar button.active,
.EasyMDEContainer .editor-toolbar button:hover {
    background: rgba(26, 54, 93, 0.1);
    border-color: var(--primary, #1a365d);
}
.EasyMDEContainer .editor-preview {
    font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
    font-size: 0.875rem;
    color: var(--text-body, #374151);
    padding: 0.75rem;
}
.EasyMDEContainer .editor-preview pre {
    background: #f8f9fa;
    padding: 0.5rem;
    border-radius: 4px;
}
.EasyMDEContainer .editor-preview blockquote {
    border-left: 3px solid #d1d5db;
    padding-left: 0.75rem;
    color: var(--text-muted, #6b7280);
}
</style>
@endpush

@push('scripts')
<script src="{{ asset('js/vendor/dompurify-3.5.2/purify.min.js') }}"
        integrity="sha384-Zde7GXYEqivtf6MDEdlJYlSvFw8HvMuFNe97MxA/ZaALvsMNSB/+vUheqcIZyTlL" crossorigin="anonymous"></script>
<script src="{{ asset('js/vendor/easymde-2.18.0/easymde.min.js') }}"
        integrity="sha384-KtB38COewxfrhJxoN2d+olxJAeT08LF8cVZ6DQ8Poqu89zIptqO6zAXoIxpGNWYE" crossorigin="anonymous"></script>
<script>
// Renders every EasyMDE preview, full and side by side. EasyMDE edits the HTML
// after its own sanitizerFunction, so the cleaning is done here, on the final HTML.
// The result goes in as nodes; null tells EasyMDE to write nothing itself.
window.renderMarkdownPreview = function(editor, text, preview) {
    var content;
    try {
        if (!window.DOMPurify || !window.DOMPurify.isSupported) throw new Error('DOMPurify is not available');
        content = window.DOMPurify.sanitize(editor.markdown(text), {
            ALLOWED_TAGS: ['p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 'del', 's', 'a', 'img', 'ul', 'ol', 'li',
                'table', 'thead', 'tbody', 'tr', 'th', 'td', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
                'blockquote', 'pre', 'code', 'span', 'div'],
            ALLOWED_ATTR: ['href', 'src', 'alt', 'title', 'width', 'height', 'align', 'start'],
            ALLOW_DATA_ATTR: false,
            ALLOW_ARIA_ATTR: false,
            RETURN_DOM_FRAGMENT: true
        });
        content.querySelectorAll('a[href]').forEach(function(link) {
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
        });
        // A picture stays only when its address, as the browser resolves it, is
        // <this site>/attachments/<number>/<file name>. Any other becomes text: its address,
        // or its alt text when it has no address, or [picture] when it has neither.
        // The nodes still belong to the document DOMPurify parsed them in, so no picture has loaded yet.
        var address = document.createElement('a');
        address.href = @json(url('attachments').'/');
        var attachments = address.href;
        content.querySelectorAll('img').forEach(function(img) {
            var typed = img.getAttribute('src') || '';
            address.href = typed;
            var resolved = address.href;
            if (resolved.startsWith(attachments) && /^[0-9]+\/(?!.*%(?:2f|5c))[^\/?#]+$/i.test(resolved.slice(attachments.length))) {
                img.setAttribute('src', resolved);
                return;
            }
            var shown = document.createElement('span');
            shown.className = 'text-break';
            shown.textContent = typed.trim() || (img.getAttribute('alt') || '').trim() || '[picture]';
            img.replaceWith(shown);
        });
    } catch (err) {
        // Without cleaned HTML the preview shows the text as typed.
        console.error('Preview shown as plain text:', err);
        content = document.createElement('pre');
        content.textContent = text;
    }
    preview.replaceChildren(content);
    return null;
};

document.addEventListener('DOMContentLoaded', function() {
    // Without EasyMDE the plain textareas stay as they are.
    if (!window.EasyMDE) return;

    // Custom toolbar buttons using Bootstrap Icons (already loaded in layout)
    var btn = function(name, action, icon, title) {
        return { name: name, action: action, className: 'bi bi-' + icon, title: title };
    };
    var buttons = {
        'bold':           btn('bold', EasyMDE.toggleBold, 'type-bold', 'Bold'),
        'italic':         btn('italic', EasyMDE.toggleItalic, 'type-italic', 'Italic'),
        'heading':        btn('heading', EasyMDE.toggleHeadingSmaller, 'type-h2', 'Heading'),
        'unordered-list': btn('unordered-list', EasyMDE.toggleUnorderedList, 'list-ul', 'Unordered List'),
        'ordered-list':   btn('ordered-list', EasyMDE.toggleOrderedList, 'list-ol', 'Ordered List'),
        'link':           btn('link', EasyMDE.drawLink, 'link-45deg', 'Link'),
        'code':           btn('code', EasyMDE.toggleCodeBlock, 'code-slash', 'Code'),
        'quote':          btn('quote', EasyMDE.toggleBlockquote, 'blockquote-left', 'Quote'),
        'preview':        { name: 'preview', action: EasyMDE.togglePreview, className: 'bi bi-eye no-disable', noDisable: true, title: 'Preview' },
        'side-by-side':   { name: 'side-by-side', action: EasyMDE.toggleSideBySide, className: 'bi bi-layout-split no-disable', noDisable: true, noMobile: true, title: 'Side by Side' },
    };

    function buildToolbar(names) {
        return names.map(function(n) { return n === '|' ? '|' : buttons[n]; });
    }

    var toolbars = {
        minimal: buildToolbar(['bold', 'italic', '|', 'unordered-list', '|', 'preview']),
        standard: buildToolbar(['bold', 'italic', 'heading', '|', 'unordered-list', 'ordered-list', '|', 'link', 'code', 'quote', '|', 'preview']),
        email: buildToolbar(['bold', 'italic', 'heading', '|', 'unordered-list', 'ordered-list', '|', 'link', 'code', 'quote', '|', 'preview'])
    };

    function initEasyMDE(el) {
        if (el.dataset.easymdeInit) return;
        el.dataset.easymdeInit = 'true';

        var toolbarType = el.dataset.toolbar || 'standard';
        var rows = parseInt(el.rows) || 4;

        var editor = new EasyMDE({
            element: el,
            toolbar: toolbars[toolbarType] || toolbars.standard,
            spellChecker: false,
            status: false,
            placeholder: el.placeholder || '',
            minHeight: (rows * 24) + 'px',
            autoDownloadFontAwesome: false,
            forceSync: true,
            previewRender: function(text, preview) {
                return window.renderMarkdownPreview(this.parent, text, preview);
            },
            renderingConfig: {
                codeSyntaxHighlighting: false
            }
        });

        // Expose instance for external access (e.g., AI draft reply)
        el.easyMDE = editor;

        // Image paste/drop upload
        var uploadUrl = el.dataset.uploadUrl;
        if (uploadUrl && editor.codemirror) {
            var cm = editor.codemirror;

            function uploadImage(file) {
                var formData = new FormData();
                formData.append('file', file);
                if (el.dataset.noteId) formData.append('note_id', el.dataset.noteId);

                // Insert placeholder
                var placeholder = '![Uploading ' + file.name + '...]()';
                cm.replaceSelection(placeholder);

                fetch(uploadUrl, {
                    method: 'POST',
                    body: formData,
                    headers: {
                        'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                        'Accept': 'application/json'
                    },
                })
                .then(function(r) { return r.json(); })
                .then(function(data) {
                    var content = cm.getValue();
                    cm.setValue(content.replace(placeholder, data.markdown));
                })
                .catch(function(err) {
                    var content = cm.getValue();
                    cm.setValue(content.replace(placeholder, ''));
                    console.error('Image upload failed:', err);
                });
            }

            cm.on('paste', function(cm, event) {
                var items = (event.clipboardData || event.originalEvent.clipboardData).items;
                for (var i = 0; i < items.length; i++) {
                    if (items[i].type.indexOf('image') === 0) {
                        event.preventDefault();
                        uploadImage(items[i].getAsFile());
                        return;
                    }
                }
            });

            cm.on('drop', function(cm, event) {
                var files = event.dataTransfer.files;
                for (var i = 0; i < files.length; i++) {
                    if (files[i].type.indexOf('image') === 0) {
                        event.preventDefault();
                        uploadImage(files[i]);
                        return;
                    }
                }
            });
        }

        // Ensure sync before form submit
        var form = el.closest('form');
        if (form) {
            form.addEventListener('submit', function() {
                el.value = editor.value();
            });
        }
    }

    // Initialize editors visible on page load
    document.querySelectorAll('.markdown-editor-target').forEach(initEasyMDE);

    // Initialize lazy editors when their Bootstrap modal opens
    document.addEventListener('shown.bs.modal', function(event) {
        event.target.querySelectorAll('.markdown-editor-lazy').forEach(function(el) {
            initEasyMDE(el);
            // CodeMirror needs a refresh after becoming visible
            if (el.easyMDE) el.easyMDE.codemirror.refresh();
        });
    });
});
</script>
@endpush
@endonce
