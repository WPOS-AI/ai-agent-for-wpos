/**
 * WPOS - Minimal Widget Builder
 */
(function($) {
    'use strict';

    window.EWB = {
        state: {
            widget: null,
            controls: [],
            selectedControl: null,
            selectedSection: null,
            dataSource: { type: '', config: {} },
            isDirty: false,
            viewMode: 'visual',
            templateMode: 'code' // 'code' or 'visual'
        },
        editors: {},
        monacoLoaded: false,

        init: function() {
            if ($('.ewb-editor-wrap').length) this.initEditor();
            else if ($('.ewb-widgets-list').length) this.initWidgetList();
        },

        initEditor: function() {
            this.loadState();
            this.initCodeEditors();
            this.bindEvents();
            this.renderControls();
            this.renderDataSourceFields();

            $(window).on('beforeunload', function() {
                if (EWB.state.isDirty) return 'Unsaved changes will be lost.';
            });
        },

        loadState: function() {
            this.state.widget = {
                id: parseInt($('input[name="widget_id"]').val()) || 0,
                name: $('#widget_name').val() || '',
                title: $('#widget_title').val() || '',
                icon: $('#widget_icon').val() || 'eicon-code'
            };
            try { this.state.controls = JSON.parse($('#widget_controls').val() || '[]'); } catch(e) { this.state.controls = []; }
            this.state.dataSource.type = $('#data_source_type').val() || '';
            try {
                var rawConfig = JSON.parse($('#data_source_config').val() || '{}');
                // Convert key-value array format to associative object if needed
                if (Array.isArray(rawConfig) && rawConfig.length > 0 && rawConfig[0].key !== undefined) {
                    var converted = {};
                    rawConfig.forEach(function(item) {
                        if (item.key) converted[item.key] = item.value || '';
                    });
                    this.state.dataSource.config = converted;
                } else {
                    this.state.dataSource.config = rawConfig;
                }
            } catch(e) { this.state.dataSource.config = {}; }
        },

        initCodeEditors: function() {
            var self = this;

            // Monaco ships with the plugin (assets/monaco-editor-0.55.1/package/min);
            // PHP passes its URL. No CDN fallback: without it, use plain textareas.
            var monacoBase = (typeof wposEwb !== 'undefined' && wposEwb.monacoBase)
                ? wposEwb.monacoBase
                : '';
            if (!monacoBase) {
                self.fallbackToTextareas('Code editor unavailable. Using basic editor.');
                return;
            }

            // Show loading state on textareas
            ['html', 'css', 'js'].forEach(function(type) {
                var textarea = document.getElementById('template_' + type);
                if (textarea) {
                    var pane = textarea.closest('.ewb-template-pane');
                    if (pane && !pane.querySelector('.ewb-editor-loading')) {
                        var loader = document.createElement('div');
                        loader.className = 'ewb-editor-loading';
                        loader.innerHTML = '<div class="ewb-spinner"></div><span>Loading editor...</span>';
                        loader.style.cssText = 'position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);text-align:center;color:#888;z-index:10;';
                        pane.appendChild(loader);
                    }
                }
            });

            // Save original AMD functions to prevent conflicts with WordPress scripts
            var originalDefine = window.define;
            var originalRequire = window.require;

            // Load Monaco loader dynamically to avoid conflicts
            var loaderScript = document.createElement('script');
            loaderScript.src = monacoBase + '/vs/loader.js';
            loaderScript.onload = function() {
                // Monaco's require is now available
                var monacoRequire = window.require;

                // Restore original AMD functions for WordPress compatibility
                if (originalDefine) {
                    window.define = originalDefine;
                }
                // Keep Monaco's require available under a different name
                window.monacoRequire = monacoRequire;

                // Configure Monaco's AMD loader
                monacoRequire.config({
                    paths: {
                        'vs': monacoBase + '/vs'
                    }
                });

                // Configure Monaco environment for web workers (Monaco 0.55.x structure)
                var wposMonacoEnv = {
                    getWorker: function(workerId, label) {
                        // Worker file mapping for Monaco 0.55.x (hashed filenames)
                        var workerFiles = {
                            'json': 'json.worker-DKiEKt88.js',
                            'css': 'css.worker-HnVq6Ewq.js',
                            'scss': 'css.worker-HnVq6Ewq.js',
                            'less': 'css.worker-HnVq6Ewq.js',
                            'html': 'html.worker-B51mlPHg.js',
                            'handlebars': 'html.worker-B51mlPHg.js',
                            'razor': 'html.worker-B51mlPHg.js',
                            'typescript': 'ts.worker-CMbG-7ft.js',
                            'javascript': 'ts.worker-CMbG-7ft.js'
                        };

                        var workerFile = workerFiles[label] || 'editor.worker-Be8ye1pW.js';
                        // The free package ships only the base editor worker.
                        var shipped = (typeof wposEwb !== 'undefined' && Array.isArray(wposEwb.monacoWorkers))
                            ? wposEwb.monacoWorkers : null;
                        if (shipped && shipped.indexOf(workerFile) === -1) {
                            workerFile = 'editor.worker-Be8ye1pW.js';
                        }
                        var workerUrl = monacoBase + '/vs/assets/' + workerFile;

                        // Create blob URL for cross-origin worker loading
                        var blob = new Blob([
                            'self.MonacoEnvironment = { baseUrl: "' + monacoBase + '/" };',
                            'importScripts("' + workerUrl + '");'
                        ], { type: 'application/javascript' });

                        return new Worker(URL.createObjectURL(blob));
                    }
                };
                window.MonacoEnvironment = wposMonacoEnv;

                // Set timeout for Monaco loading
                var loadTimeout = setTimeout(function() {
                    console.error('Monaco editor loading timed out');
                    self.fallbackToTextareas('Editor loading timed out. Using basic editor.');
                }, 15000);

                // Load Monaco editor
                monacoRequire(['vs/editor/editor.main'], function(monaco) {
                    clearTimeout(loadTimeout);
                    // editor.main overwrites MonacoEnvironment with its own
                    // getWorker, which asks for every language worker.
                    window.MonacoEnvironment = wposMonacoEnv;
                    self.disableUnshippedLanguageServices(monaco);
                    self.initMonacoEditors(monaco, monacoBase);
                }, function(error) {
                    clearTimeout(loadTimeout);
                    console.error('Monaco editor failed to load:', error);
                    self.fallbackToTextareas('Failed to load code editor. Using basic editor.');
                });
            };

            loaderScript.onerror = function() {
                console.error('Failed to load Monaco loader script');
                self.fallbackToTextareas('Failed to load code editor. Using basic editor.');
            };

            document.head.appendChild(loaderScript);
        },

        /**
         * Turn off the worker-backed language services whose worker file the
         * package does not ship (the free build keeps only the base editor
         * worker). Syntax colouring is Monarch and keeps working.
         */
        disableUnshippedLanguageServices: function(monaco) {
            var shipped = (typeof wposEwb !== 'undefined' && Array.isArray(wposEwb.monacoWorkers))
                ? wposEwb.monacoWorkers : null;
            if (!shipped || !monaco || !monaco.languages) {
                return;
            }
            var has = function(prefix) {
                return shipped.some(function(f) { return f.indexOf(prefix) === 0; });
            };
            var off = function(defaults) {
                if (!defaults || typeof defaults.setModeConfiguration !== 'function') {
                    return;
                }
                var config = {};
                Object.keys(defaults.modeConfiguration || {}).forEach(function(key) {
                    config[key] = false;
                });
                defaults.setModeConfiguration(config);
            };
            var langs = monaco.languages;
            if (!has('ts.worker') && langs.typescript) {
                off(langs.typescript.typescriptDefaults);
                off(langs.typescript.javascriptDefaults);
            }
            if (!has('css.worker') && langs.css) {
                off(langs.css.cssDefaults);
                off(langs.css.scssDefaults);
                off(langs.css.lessDefaults);
            }
            if (!has('html.worker') && langs.html) {
                off(langs.html.htmlDefaults);
                off(langs.html.handlebarDefaults);
                off(langs.html.razorDefaults);
            }
            if (!has('json.worker') && langs.json) {
                off(langs.json.jsonDefaults);
            }
        },

        /**
         * Initialize Monaco editors after Monaco is loaded
         */
        initMonacoEditors: function(monaco, monacoBase) {
            var self = this;
                // Define custom Twig language for HTML/Twig editor
                monaco.languages.register({ id: 'twig' });
                monaco.languages.setMonarchTokensProvider('twig', {
                    defaultToken: '',
                    tokenPostfix: '.twig',

                    brackets: [
                        { open: '{%', close: '%}', token: 'delimiter.twig' },
                        { open: '{{', close: '}}', token: 'delimiter.twig' },
                        { open: '{#', close: '#}', token: 'comment.twig' },
                        { open: '<', close: '>', token: 'delimiter.html' },
                        { open: '{', close: '}', token: 'delimiter.curly' },
                        { open: '[', close: ']', token: 'delimiter.square' },
                        { open: '(', close: ')', token: 'delimiter.parenthesis' }
                    ],

                    keywords: [
                        'if', 'else', 'elseif', 'endif', 'for', 'endfor', 'in', 'not', 'and', 'or',
                        'set', 'endset', 'block', 'endblock', 'extends', 'include', 'import', 'from',
                        'macro', 'endmacro', 'autoescape', 'endautoescape', 'raw', 'endraw',
                        'filter', 'endfilter', 'spaceless', 'endspaceless', 'verbatim', 'endverbatim',
                        'with', 'endwith', 'apply', 'endapply', 'embed', 'endembed', 'use',
                        'true', 'false', 'null', 'none', 'is', 'defined', 'empty', 'even', 'odd',
                        'same', 'as', 'loop', 'parent', 'items', 'item', 'uc_id'
                    ],

                    filters: [
                        'abs', 'batch', 'capitalize', 'column', 'convert_encoding', 'country_name',
                        'currency_name', 'currency_symbol', 'date', 'date_modify', 'default', 'e',
                        'escape', 'filter', 'first', 'format', 'format_currency', 'format_date',
                        'format_datetime', 'format_number', 'format_time', 'html_to_markdown',
                        'inky_to_html', 'inline_css', 'join', 'json_encode', 'keys', 'language_name',
                        'last', 'length', 'locale_name', 'lower', 'map', 'markdown_to_html', 'merge',
                        'nl2br', 'number_format', 'raw', 'reduce', 'replace', 'reverse', 'round',
                        'slice', 'slug', 'sort', 'spaceless', 'split', 'striptags', 'timezone_name',
                        'title', 'trim', 'u', 'upper', 'url_encode', 'truncate', 'words', 'wpdate',
                        'esc_html', 'esc_attr', 'time_ago'
                    ],

                    tokenizer: {
                        root: [
                            [/\{#/, 'comment.twig', '@twigComment'],
                            [/\{%[-~]?/, 'delimiter.twig', '@twigTag'],
                            [/\{\{[-~]?/, 'delimiter.twig', '@twigOutput'],
                            [/<!DOCTYPE/, 'metatag.html', '@doctype'],
                            [/<!--/, 'comment.html', '@htmlComment'],
                            [/<script/, 'tag.html', '@script'],
                            [/<style/, 'tag.html', '@style'],
                            [/<\/?[\w-]+/, 'tag.html', '@htmlTag'],
                            [/&[\w#]+;/, 'string.html'],
                            [/./, 'content.html']
                        ],

                        twigComment: [
                            [/#\}/, 'comment.twig', '@pop'],
                            [/./, 'comment.twig']
                        ],

                        twigTag: [
                            [/[-~]?%\}/, 'delimiter.twig', '@pop'],
                            [/\b(if|else|elseif|endif|for|endfor|set|endset|block|endblock|extends|include|import|from|macro|endmacro|with|endwith|apply|endapply|embed|endembed|use|autoescape|endautoescape|raw|endraw|filter|endfilter|spaceless|endspaceless|verbatim|endverbatim|in|not|and|or|is|as)\b/, 'keyword.twig'],
                            [/\b(true|false|null|none|defined|empty|even|odd|same|loop|parent)\b/, 'keyword.twig'],
                            [/"[^"]*"/, 'string.twig'],
                            [/'[^']*'/, 'string.twig'],
                            [/\d+(\.\d+)?/, 'number.twig'],
                            [/[\w_]+/, 'variable.twig'],
                            [/[|]/, 'operator.twig'],
                            [/./, '']
                        ],

                        twigOutput: [
                            [/[-~]?\}\}/, 'delimiter.twig', '@pop'],
                            [/\|[\w_]+/, 'filter.twig'],
                            [/"[^"]*"/, 'string.twig'],
                            [/'[^']*'/, 'string.twig'],
                            [/\d+(\.\d+)?/, 'number.twig'],
                            [/\b(true|false|null|none)\b/, 'keyword.twig'],
                            [/[\w_]+\.[\w_]+/, 'variable.property.twig'],
                            [/[\w_]+/, 'variable.twig'],
                            [/./, '']
                        ],

                        htmlTag: [
                            [/\/?>/, 'tag.html', '@pop'],
                            [/[\w-]+(?==)/, 'attribute.name.html'],
                            [/=/, 'delimiter.html'],
                            [/"[^"]*"/, 'attribute.value.html'],
                            [/'[^']*'/, 'attribute.value.html'],
                            [/\{%[-~]?/, 'delimiter.twig', '@twigTag'],
                            [/\{\{[-~]?/, 'delimiter.twig', '@twigOutput'],
                            [/./, '']
                        ],

                        htmlComment: [
                            [/-->/, 'comment.html', '@pop'],
                            [/./, 'comment.html']
                        ],

                        doctype: [
                            [/>/, 'metatag.html', '@pop'],
                            [/./, 'metatag.html']
                        ],

                        script: [
                            [/<\/script\s*>/, 'tag.html', '@pop'],
                            [/./, 'source.js']
                        ],

                        style: [
                            [/<\/style\s*>/, 'tag.html', '@pop'],
                            [/./, 'source.css']
                        ]
                    }
                });

                // Define custom CSS theme with Twig colors
                monaco.editor.defineTheme('ewb-dark', {
                    base: 'vs-dark',
                    inherit: true,
                    rules: [
                        { token: 'delimiter.twig', foreground: 'e6db74' },
                        { token: 'keyword.twig', foreground: 'f92672' },
                        { token: 'variable.twig', foreground: '66d9ef' },
                        { token: 'variable.property.twig', foreground: 'a6e22e' },
                        { token: 'filter.twig', foreground: 'ae81ff' },
                        { token: 'string.twig', foreground: 'e6db74' },
                        { token: 'number.twig', foreground: 'ae81ff' },
                        { token: 'comment.twig', foreground: '75715e' },
                        { token: 'tag.html', foreground: 'f92672' },
                        { token: 'attribute.name.html', foreground: 'a6e22e' },
                        { token: 'attribute.value.html', foreground: 'e6db74' },
                        { token: 'comment.html', foreground: '75715e' },
                        { token: 'content.html', foreground: 'f8f8f2' }
                    ],
                    colors: {
                        'editor.background': '#1e1e1e',
                        'editor.foreground': '#d4d4d4',
                        'editorCursor.foreground': '#ffffff',
                        'editor.lineHighlightBackground': '#2d2d2d',
                        'editorLineNumber.foreground': '#858585',
                        'editor.selectionBackground': '#264f78',
                        'editor.inactiveSelectionBackground': '#3a3d41'
                    }
                });

            // Editor configurations for each type
            var editorConfigs = {
                html: { language: 'twig', tabSize: 4 },
                css: { language: 'css', tabSize: 4 },
                js: { language: 'javascript', tabSize: 2 }
            };

            // Initialize editors
            ['html', 'css', 'js'].forEach(function(type) {
                var textarea = document.getElementById('template_' + type);
                if (!textarea) {
                    console.warn('Textarea not found: template_' + type);
                    return;
                }

                // Create container for Monaco
                var container = document.createElement('div');
                container.id = 'monaco_' + type;
                container.className = 'ewb-monaco-editor';
                textarea.parentNode.insertBefore(container, textarea);
                textarea.style.display = 'none';

                // Ensure container has dimensions
                var pane = container.closest('.ewb-template-pane');
                if (pane) {
                    // Make sure pane has position relative
                    pane.style.position = 'relative';
                    container.style.position = 'absolute';
                    container.style.top = '0';
                    container.style.left = '0';
                    container.style.right = '0';
                    container.style.bottom = '0';
                    container.style.minHeight = '400px';
                } else {
                    // Fallback if not in a pane
                    container.style.width = '100%';
                    container.style.height = '500px';
                }

                var config = editorConfigs[type];
                try {
                    var editor = monaco.editor.create(container, {
                        value: textarea.value,
                        language: config.language,
                        theme: 'ewb-dark',
                        tabSize: config.tabSize,
                        insertSpaces: true,
                        automaticLayout: true,
                        minimap: { enabled: true, scale: 1, showSlider: 'mouseover' },
                        lineNumbers: 'on',
                        renderLineHighlight: 'all',
                        scrollBeyondLastLine: false,
                        fontSize: 13,
                        fontFamily: "'Fira Code', 'Cascadia Code', 'JetBrains Mono', Consolas, 'Courier New', monospace",
                        fontLigatures: true,
                        wordWrap: 'on',
                        wrappingIndent: 'indent',
                        folding: true,
                        foldingStrategy: 'indentation',
                        bracketPairColorization: { enabled: true },
                        guides: {
                            bracketPairs: true,
                            indentation: true
                        },
                        suggest: {
                            insertMode: 'replace',
                            filterGraceful: true,
                            snippetsPreventQuickSuggestions: false
                        },
                        quickSuggestions: {
                            other: true,
                            comments: false,
                            strings: true
                        },
                        parameterHints: { enabled: true },
                        formatOnPaste: true,
                        formatOnType: true,
                        autoClosingBrackets: 'always',
                        autoClosingQuotes: 'always',
                        autoSurround: 'languageDefined',
                        linkedEditing: true,
                        cursorBlinking: 'smooth',
                        cursorSmoothCaretAnimation: 'on',
                        smoothScrolling: true,
                        mouseWheelZoom: true,
                        contextmenu: true,
                        copyWithSyntaxHighlighting: true,
                        multiCursorModifier: 'ctrlCmd',
                        accessibilitySupport: 'auto'
                    });

                    // Store editor reference
                    self.editors[type] = editor;

                    // Sync changes to textarea
                    editor.onDidChangeModelContent(function() {
                        textarea.value = editor.getValue();
                        self.state.isDirty = true;
                    });

                    // Add save method for compatibility
                    editor.save = function() {
                        textarea.value = editor.getValue();
                    };

                    // Force layout after a short delay to ensure container has dimensions
                    setTimeout(function() {
                        editor.layout();
                    }, 100);
                } catch (err) {
                    console.error('Failed to create Monaco editor for ' + type + ':', err);
                    // Show the textarea as fallback
                    textarea.style.display = 'block';
                    if (container.parentNode) {
                        container.parentNode.removeChild(container);
                    }
                }
            });

            // Expose editors globally for visual editor integration
            window.ewbMonacoEditors = self.editors;

            // Initialize Emmet for HTML/CSS
            if (typeof emmetMonaco !== 'undefined') {
                emmetMonaco.emmetHTML(monaco);
                emmetMonaco.emmetCSS(monaco);
            }

            // Register Twig completions
            monaco.languages.registerCompletionItemProvider('twig', {
                    triggerCharacters: ['{', '%', '|', '.'],
                    provideCompletionItems: function(model, position) {
                        var textUntilPosition = model.getValueInRange({
                            startLineNumber: position.lineNumber,
                            startColumn: 1,
                            endLineNumber: position.lineNumber,
                            endColumn: position.column
                        });

                        var word = model.getWordUntilPosition(position);
                        var range = {
                            startLineNumber: position.lineNumber,
                            endLineNumber: position.lineNumber,
                            startColumn: word.startColumn,
                            endColumn: word.endColumn
                        };

                        var suggestions = [];

                        // Twig tags
                        if (textUntilPosition.match(/\{%\s*$/)) {
                            var tags = [
                                { label: 'if', insertText: 'if ${1:condition} %}${0}{% endif', detail: 'Conditional block' },
                                { label: 'for', insertText: 'for ${1:item} in ${2:items} %}${0}{% endfor', detail: 'Loop over items' },
                                { label: 'set', insertText: 'set ${1:var} = ${2:value} %}', detail: 'Set variable' },
                                { label: 'block', insertText: 'block ${1:name} %}${0}{% endblock', detail: 'Define block' },
                                { label: 'include', insertText: 'include "${1:template}" %}', detail: 'Include template' },
                                { label: 'extends', insertText: 'extends "${1:template}" %}', detail: 'Extend template' },
                                { label: 'macro', insertText: 'macro ${1:name}(${2:args}) %}${0}{% endmacro', detail: 'Define macro' }
                            ];

                            tags.forEach(function(tag) {
                                suggestions.push({
                                    label: tag.label,
                                    kind: monaco.languages.CompletionItemKind.Snippet,
                                    insertText: tag.insertText,
                                    insertTextRules: monaco.languages.CompletionItemInsertTextRule.InsertAsSnippet,
                                    detail: tag.detail,
                                    range: range
                                });
                            });
                        }

                        // Twig filters after pipe
                        if (textUntilPosition.match(/\|\s*\w*$/)) {
                            var filters = [
                                { label: 'default', insertText: 'default(${1:value})', detail: 'Default value if empty' },
                                { label: 'escape', insertText: 'escape', detail: 'HTML escape' },
                                { label: 'esc_html', insertText: 'esc_html', detail: 'WordPress HTML escape' },
                                { label: 'esc_attr', insertText: 'esc_attr', detail: 'WordPress attribute escape' },
                                { label: 'raw', insertText: 'raw', detail: 'Output without escaping' },
                                { label: 'lower', insertText: 'lower', detail: 'Lowercase' },
                                { label: 'upper', insertText: 'upper', detail: 'Uppercase' },
                                { label: 'title', insertText: 'title', detail: 'Title case' },
                                { label: 'capitalize', insertText: 'capitalize', detail: 'Capitalize first letter' },
                                { label: 'trim', insertText: 'trim', detail: 'Trim whitespace' },
                                { label: 'striptags', insertText: 'striptags', detail: 'Strip HTML tags' },
                                { label: 'nl2br', insertText: 'nl2br', detail: 'Newline to <br>' },
                                { label: 'truncate', insertText: 'truncate(${1:100})', detail: 'Truncate to characters' },
                                { label: 'words', insertText: 'words(${1:20})', detail: 'Truncate to words' },
                                { label: 'wpdate', insertText: 'wpdate("${1:M j, Y}")', detail: 'WordPress date format' },
                                { label: 'time_ago', insertText: 'time_ago', detail: 'Relative time' },
                                { label: 'join', insertText: 'join("${1:, }")', detail: 'Join array' },
                                { label: 'split', insertText: 'split("${1:,}")', detail: 'Split string' },
                                { label: 'slice', insertText: 'slice(${1:0}, ${2:10})', detail: 'Slice array/string' },
                                { label: 'first', insertText: 'first', detail: 'First element' },
                                { label: 'last', insertText: 'last', detail: 'Last element' },
                                { label: 'length', insertText: 'length', detail: 'Length/count' },
                                { label: 'keys', insertText: 'keys', detail: 'Get array keys' },
                                { label: 'reverse', insertText: 'reverse', detail: 'Reverse array/string' },
                                { label: 'sort', insertText: 'sort', detail: 'Sort array' },
                                { label: 'merge', insertText: 'merge(${1:array})', detail: 'Merge arrays' },
                                { label: 'json_encode', insertText: 'json_encode', detail: 'JSON encode' },
                                { label: 'number_format', insertText: 'number_format(${1:2}, "${2:.}", "${3:,}")', detail: 'Format number' },
                                { label: 'date', insertText: 'date("${1:Y-m-d}")', detail: 'Date format' },
                                { label: 'replace', insertText: 'replace({"${1:search}": "${2:replace}"})', detail: 'Replace text' },
                                { label: 'format', insertText: 'format(${1:args})', detail: 'sprintf format' }
                            ];

                            filters.forEach(function(filter) {
                                suggestions.push({
                                    label: filter.label,
                                    kind: monaco.languages.CompletionItemKind.Function,
                                    insertText: filter.insertText,
                                    insertTextRules: monaco.languages.CompletionItemInsertTextRule.InsertAsSnippet,
                                    detail: filter.detail,
                                    range: range
                                });
                            });
                        }

                        // Template variables
                        if (textUntilPosition.match(/\{\{[-~]?\s*\w*$/) || textUntilPosition.match(/\{%.*?\s+\w*$/)) {
                            var variables = [
                                { label: 'uc_id', detail: 'Unique widget ID' },
                                { label: 'items', detail: 'Data source items' },
                                { label: 'item', detail: 'Current loop item' },
                                { label: 'loop', detail: 'Loop variables' },
                                { label: 'loop.index', detail: 'Current iteration (1-indexed)' },
                                { label: 'loop.index0', detail: 'Current iteration (0-indexed)' },
                                { label: 'loop.first', detail: 'Is first iteration' },
                                { label: 'loop.last', detail: 'Is last iteration' },
                                { label: 'loop.length', detail: 'Total iterations' },
                                { label: 'is_editor', detail: 'In Elementor editor' },
                                { label: 'current_user', detail: 'Current WordPress user' },
                                { label: 'current_user.ID', detail: 'Current user ID' }
                            ];

                            variables.forEach(function(v) {
                                suggestions.push({
                                    label: v.label,
                                    kind: monaco.languages.CompletionItemKind.Variable,
                                    insertText: v.label,
                                    detail: v.detail,
                                    range: range
                                });
                            });
                        }

                        return { suggestions: suggestions };
                    }
                });

            // Remove loading indicators
            document.querySelectorAll('.ewb-editor-loading').forEach(function(el) {
                el.remove();
            });

            // Mark Monaco as loaded
            self.monacoLoaded = true;
        },

        /**
         * Fallback to basic textareas when Monaco fails
         */
        fallbackToTextareas: function(message) {
            // Remove loading indicators
            document.querySelectorAll('.ewb-editor-loading').forEach(function(el) {
                el.remove();
            });

            // Show textareas and style them
            ['html', 'css', 'js'].forEach(function(type) {
                var textarea = document.getElementById('template_' + type);
                if (textarea) {
                    textarea.style.display = 'block';
                    textarea.style.width = '100%';
                    textarea.style.height = '100%';
                    textarea.style.minHeight = '400px';
                    textarea.style.fontFamily = 'Consolas, Monaco, monospace';
                    textarea.style.fontSize = '13px';
                    textarea.style.padding = '12px';
                    textarea.style.border = 'none';
                    textarea.style.background = '#1e1e1e';
                    textarea.style.color = '#d4d4d4';
                }
            });

            // Show warning to user
            if (message) {
                this.toast(message, 'warning');
            }

            this.monacoLoaded = false;
        },

        bindEvents: function() {
            var self = this;

            // Form changes
            $('#widget_name, #widget_title, #widget_icon').on('input', function() {
                self.state.isDirty = true;
                self.state.widget[$(this).attr('id').replace('widget_', '')] = $(this).val();
            });

            // Auto-generate name from title
            $('#widget_title').on('input', function() {
                var $name = $('#widget_name');
                if (!$name.prop('readonly') && !$name.data('manual')) {
                    $name.val($(this).val().toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, ''));
                }
            });
            $('#widget_name').on('input', function() { $(this).data('manual', true); });

            // Save
            $('#ewb-save-widget').on('click', function(e) { e.preventDefault(); self.save(); });
            $('#ewb-preview-widget').on('click', function(e) { e.preventDefault(); self.preview(); });

            // Template tabs
            $('.ewb-template-tab').on('click', function() {
                var tab = $(this).data('tab');
                $('.ewb-template-tab, .ewb-template-pane').removeClass('active');
                $(this).addClass('active');
                $('.ewb-template-pane[data-tab="' + tab + '"]').addClass('active');
                // Monaco editors handle layout automatically with automaticLayout: true
                // But we can force a layout update after tab switch
                if (self.editors[tab] && self.editors[tab].layout) {
                    setTimeout(function() { self.editors[tab].layout(); }, 10);
                }
            });

            // Template mode toggle (Visual/Code)
            $('.ewb-template-mode-toggle button').on('click', function() {
                var mode = $(this).data('mode');
                self.switchTemplateMode(mode);
            });

            // Left panel tabs
            $('.ewb-panel-left .ewb-tab').on('click', function() {
                var tab = $(this).data('tab');
                $('.ewb-panel-left .ewb-tab, .ewb-panel-left .ewb-tab-content').removeClass('active');
                $(this).addClass('active');
                $('.ewb-panel-left .ewb-tab-content[data-tab="' + tab + '"]').addClass('active');
            });

            // View toggle
            $('.ewb-view-toggle button').on('click', function() {
                var mode = $(this).data('mode');
                self.state.viewMode = mode;
                $('.ewb-view-toggle button').removeClass('active');
                $(this).addClass('active');
                if (mode === 'json') {
                    $('.ewb-controls-visual').hide();
                    $('.ewb-controls-json').show();
                    $('#widget_controls').val(JSON.stringify(self.state.controls, null, 2));
                } else {
                    $('.ewb-controls-json').hide();
                    $('.ewb-controls-visual').show();
                    try { self.state.controls = JSON.parse($('#widget_controls').val() || '[]'); self.renderControls(); } catch(e) { EWB.toast('Invalid JSON', 'error'); }
                }
            });

            // Control builder events
            $(document).on('click', '.ewb-add-section-btn', function() { self.addSection(); });
            $(document).on('click', '.ewb-add-control-zone, .ewb-add-control-btn', function() {
                var idx = $(this).closest('.ewb-section-card').data('index');
                self.showControlPicker(idx);
            });
            $(document).on('click', '.ewb-section-header', function(e) {
                if (!$(e.target).closest('.ewb-section-actions, .ewb-section-drag').length) {
                    $(this).closest('.ewb-section-card').toggleClass('collapsed');
                }
            });
            $(document).on('click', '.ewb-control-item', function(e) {
                if (!$(e.target).closest('.ewb-control-actions, .ewb-control-drag').length) {
                    self.selectControl($(this).closest('.ewb-section-card').data('index'), $(this).data('index'));
                }
            });
            $(document).on('click', '.ewb-delete-section', function(e) {
                e.stopPropagation();
                if (confirm('Delete this section?')) {
                    self.state.controls.splice($(this).closest('.ewb-section-card').data('index'), 1);
                    self.state.isDirty = true;
                    self.renderControls();
                    self.renderControlEditor(null);
                }
            });
            $(document).on('click', '.ewb-delete-control', function(e) {
                e.stopPropagation();
                var si = $(this).closest('.ewb-section-card').data('index');
                var ci = $(this).closest('.ewb-control-item').data('index');
                self.state.controls[si].controls.splice(ci, 1);
                self.state.isDirty = true;
                self.renderControls();
                self.renderControlEditor(null);
            });
            $(document).on('click', '.ewb-edit-section', function(e) {
                e.stopPropagation();
                self.editSection($(this).closest('.ewb-section-card').data('index'));
            });
            $(document).on('input change', '.ewb-control-editor input, .ewb-control-editor select, .ewb-control-editor textarea', function() {
                self.updateControl($(this).attr('name'), $(this).val());
            });

            // Data source
            $(document).on('click', '.ewb-datasource-option', function() {
                var type = $(this).data('type');
                self.state.dataSource.type = type;
                self.state.dataSource.config = {};
                $('#data_source_type').val(type);
                $('#data_source_config').val('{}');
                self.state.isDirty = true;
                $('.ewb-datasource-option').removeClass('selected');
                $(this).addClass('selected');
                self.renderDataSourceFields();
            });
            $(document).on('input change', '.ewb-datasource-fields input, .ewb-datasource-fields select', function() {
                self.state.dataSource.config[$(this).attr('name')] = $(this).val();
                $('#data_source_config').val(JSON.stringify(self.state.dataSource.config));
                self.state.isDirty = true;
            });
            $(document).on('click', '.ewb-test-datasource', function() { self.testDataSource(); });

            // Preview device
            $(document).on('click', '.ewb-preview-device', function() {
                var device = $(this).data('device');
                $('.ewb-preview-device').removeClass('active');
                $(this).addClass('active');
                $('.ewb-preview-frame').removeClass('desktop tablet mobile').addClass(device);
            });
            $(document).on('click', '.ewb-preview-refresh', function() { self.preview(); });

            // Keyboard shortcuts
            $(document).on('keydown', function(e) {
                if (e.ctrlKey && e.key === 's') { e.preventDefault(); self.save(); }
                if (e.key === 'Escape') EWB.closeModal();
            });
        },

        // Controls
        renderControls: function() {
            var $list = $('.ewb-controls-list');
            if (!$list.length) return;

            if (!this.state.controls.length) {
                $list.html('<div class="ewb-controls-empty"><p>No controls yet</p><button type="button" class="ewb-btn ewb-btn-primary ewb-btn-sm ewb-add-section-btn">Add Section</button></div>');
                return;
            }

            var html = '';
            this.state.controls.forEach(function(section, si) {
                html += '<div class="ewb-section-card" data-index="' + si + '">' +
                    '<div class="ewb-section-header">' +
                        '<span class="ewb-section-drag"><i class="dashicons dashicons-menu"></i></span>' +
                        '<span class="ewb-section-icon"><i class="dashicons dashicons-' + (section.tab === 'style' ? 'art' : 'edit') + '"></i></span>' +
                        '<div class="ewb-section-info"><h4 class="ewb-section-title">' + EWB.esc(section.label || 'Section') + '</h4>' +
                        '<span class="ewb-section-meta">' + (section.tab === 'style' ? 'Style' : 'Content') + ' &bull; ' + (section.controls ? section.controls.length : 0) + ' controls</span></div>' +
                        '<div class="ewb-section-actions">' +
                            '<button type="button" class="ewb-btn ewb-btn-ghost ewb-btn-icon ewb-btn-sm ewb-edit-section"><i class="dashicons dashicons-edit"></i></button>' +
                            '<button type="button" class="ewb-btn ewb-btn-ghost ewb-btn-icon ewb-btn-sm ewb-delete-section"><i class="dashicons dashicons-trash"></i></button>' +
                        '</div>' +
                        '<span class="ewb-section-toggle"><i class="dashicons dashicons-arrow-down-alt2"></i></span>' +
                    '</div><div class="ewb-section-body">';

                (section.controls || []).forEach(function(ctrl, ci) {
                    var info = EWB.controlTypes[ctrl.type] || { icon: 'admin-generic', label: ctrl.type };
                    html += '<div class="ewb-control-item" data-index="' + ci + '">' +
                        '<span class="ewb-control-drag"><i class="dashicons dashicons-menu"></i></span>' +
                        '<span class="ewb-control-icon"><i class="dashicons dashicons-' + info.icon + '"></i></span>' +
                        '<div class="ewb-control-info"><span class="ewb-control-name">' + EWB.esc(ctrl.label || ctrl.name) + '</span>' +
                        '<span class="ewb-control-type">' + info.label + '</span></div>' +
                        '<div class="ewb-control-actions">' +
                            '<button type="button" class="ewb-btn ewb-btn-ghost ewb-btn-icon ewb-btn-sm ewb-delete-control"><i class="dashicons dashicons-trash"></i></button>' +
                        '</div></div>';
                });

                html += '<div class="ewb-add-control-zone"><i class="dashicons dashicons-plus"></i> Add Control</div></div></div>';
            });

            html += '<button type="button" class="ewb-btn ewb-btn-sm ewb-add-section-btn" style="width:100%;margin-top:8px;">Add Section</button>';
            $list.html(html);
            $('#widget_controls').val(JSON.stringify(this.state.controls, null, 2));
        },

        addSection: function() {
            this.showModal('section', { section: null, index: -1 });
        },

        editSection: function(index) {
            this.showModal('section', { section: this.state.controls[index], index: index });
        },

        selectControl: function(si, ci) {
            this.state.selectedSection = si;
            this.state.selectedControl = ci;
            $('.ewb-control-item').removeClass('selected');
            $('.ewb-section-card[data-index="' + si + '"] .ewb-control-item[data-index="' + ci + '"]').addClass('selected');
            this.renderControlEditor(this.state.controls[si].controls[ci]);
        },

        renderControlEditor: function(ctrl) {
            var $editor = $('.ewb-control-editor');
            if (!ctrl) {
                $editor.html('<div class="ewb-control-editor-empty"><p>Select a control to edit</p></div>');
                return;
            }

            var info = EWB.controlTypes[ctrl.type] || { icon: 'admin-generic', label: ctrl.type };
            var html = '<div style="margin-bottom:16px;padding-bottom:12px;border-bottom:1px solid #c3c4c7;">' +
                '<strong>' + info.label + '</strong> <span style="color:#646970;font-size:11px;">' + ctrl.type + '</span></div>';

            // Common fields
            html += '<div class="ewb-form-group"><label class="ewb-form-label">Name (ID)</label>' +
                '<input type="text" name="name" value="' + EWB.esc(ctrl.name || '') + '" class="ewb-form-input">' +
                '<span class="ewb-form-hint">Use in template: {{ ' + ctrl.name + ' }}</span></div>';

            html += '<div class="ewb-form-group"><label class="ewb-form-label">Label</label>' +
                '<input type="text" name="label" value="' + EWB.esc(ctrl.label || '') + '" class="ewb-form-input"></div>';

            html += '<div class="ewb-form-group"><label class="ewb-form-label">Default</label>' +
                '<input type="text" name="default" value="' + EWB.esc(ctrl.default || '') + '" class="ewb-form-input"></div>';

            html += '<div class="ewb-form-group"><label class="ewb-form-label">Description</label>' +
                '<input type="text" name="description" value="' + EWB.esc(ctrl.description || '') + '" class="ewb-form-input"></div>';

            // Type-specific fields
            html += this.getControlTypeFields(ctrl);

            $editor.html(html);
        },

        getControlTypeFields: function(ctrl) {
            var html = '';
            switch (ctrl.type) {
                case 'select':
                    html += '<div class="ewb-form-group"><label class="ewb-form-label">Options (JSON)</label>' +
                        '<textarea name="options" class="ewb-form-textarea" rows="3">' + EWB.esc(JSON.stringify(ctrl.options || {}, null, 2)) + '</textarea>' +
                        '<span class="ewb-form-hint">{"value": "Label", ...}</span></div>';
                    break;
                case 'slider':
                    html += '<div class="ewb-form-row">' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Min</label><input type="number" name="min" value="' + (ctrl.min || 0) + '" class="ewb-form-input"></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Max</label><input type="number" name="max" value="' + (ctrl.max || 100) + '" class="ewb-form-input"></div></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Units</label><input type="text" name="size_units" value="' + (ctrl.size_units || ['px']).join(',') + '" class="ewb-form-input">' +
                        '<span class="ewb-form-hint">px,em,%</span></div>';
                    break;
                case 'number':
                    html += '<div class="ewb-form-row">' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Min</label><input type="number" name="min" value="' + (ctrl.min || '') + '" class="ewb-form-input"></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Max</label><input type="number" name="max" value="' + (ctrl.max || '') + '" class="ewb-form-input"></div></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Step</label><input type="number" name="step" value="' + (ctrl.step || 1) + '" class="ewb-form-input"></div>';
                    break;
                case 'switcher':
                    html += '<div class="ewb-form-row">' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Label On</label><input type="text" name="label_on" value="' + EWB.esc(ctrl.label_on || 'Yes') + '" class="ewb-form-input"></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Label Off</label><input type="text" name="label_off" value="' + EWB.esc(ctrl.label_off || 'No') + '" class="ewb-form-input"></div></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Return Value</label><input type="text" name="return_value" value="' + EWB.esc(ctrl.return_value || 'yes') + '" class="ewb-form-input"></div>';
                    break;
                case 'choose':
                    html += '<div class="ewb-form-group"><label class="ewb-form-label">Options (JSON)</label>' +
                        '<textarea name="options" class="ewb-form-textarea" rows="4">' + EWB.esc(JSON.stringify(ctrl.options || {}, null, 2)) + '</textarea>' +
                        '<span class="ewb-form-hint">{"left": {"title": "Left", "icon": "eicon-text-align-left"}, ...}</span></div>';
                    break;
                case 'typography':
                case 'border':
                case 'background':
                case 'box_shadow':
                    html += '<div class="ewb-form-group"><label class="ewb-form-label">Selector</label>' +
                        '<input type="text" name="selector" value="' + EWB.esc(ctrl.selector || '{{WRAPPER}}') + '" class="ewb-form-input">' +
                        '<span class="ewb-form-hint">CSS selector for styling</span></div>';
                    break;
                case 'repeater':
                    html += '<div class="ewb-form-group"><label class="ewb-form-label">Fields (JSON)</label>' +
                        '<textarea name="fields" class="ewb-form-textarea" rows="6">' + EWB.esc(JSON.stringify(ctrl.fields || [], null, 2)) + '</textarea>' +
                        '<span class="ewb-form-hint">[{"type":"text","name":"title","label":"Title"}, ...]</span></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Title Field</label>' +
                        '<input type="text" name="title_field" value="' + EWB.esc(ctrl.title_field || '{{{ title }}}') + '" class="ewb-form-input"></div>';
                    break;
                case 'image':
                case 'gallery':
                    html += '<div class="ewb-form-group"><label class="ewb-form-label">Default URL</label>' +
                        '<input type="text" name="default_url" value="' + EWB.esc(ctrl.default?.url || '') + '" class="ewb-form-input"></div>';
                    break;
                case 'url':
                    html += '<div class="ewb-form-group"><label class="ewb-form-checkbox">' +
                        '<input type="checkbox" name="show_external" ' + (ctrl.show_external !== false ? 'checked' : '') + '> Show external link option</label></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-checkbox">' +
                        '<input type="checkbox" name="show_nofollow" ' + (ctrl.show_nofollow !== false ? 'checked' : '') + '> Show nofollow option</label></div>';
                    break;
                case 'color':
                    html += '<div class="ewb-form-group"><label class="ewb-form-checkbox">' +
                        '<input type="checkbox" name="alpha" ' + (ctrl.alpha ? 'checked' : '') + '> Enable alpha/opacity</label></div>';
                    break;
                case 'dimensions':
                    html += '<div class="ewb-form-group"><label class="ewb-form-label">Units</label>' +
                        '<input type="text" name="size_units" value="' + (ctrl.size_units || ['px','em','%']).join(',') + '" class="ewb-form-input"></div>' +
                        '<div class="ewb-form-group"><label class="ewb-form-label">Allowed Dimensions</label>' +
                        '<input type="text" name="allowed_dimensions" value="' + (ctrl.allowed_dimensions || ['top','right','bottom','left']).join(',') + '" class="ewb-form-input">' +
                        '<span class="ewb-form-hint">top,right,bottom,left</span></div>';
                    break;
            }

            // Responsive option for applicable controls
            if (['slider', 'dimensions', 'number', 'typography'].includes(ctrl.type)) {
                html += '<div class="ewb-form-group"><label class="ewb-form-checkbox">' +
                    '<input type="checkbox" name="responsive" ' + (ctrl.responsive ? 'checked' : '') + '> Enable responsive</label></div>';
            }

            // Condition for all controls
            html += '<div class="ewb-form-group"><label class="ewb-form-label">Condition</label>' +
                '<input type="text" name="condition" value="' + EWB.esc(JSON.stringify(ctrl.condition || {})) + '" class="ewb-form-input">' +
                '<span class="ewb-form-hint">{"control_name": "value"}</span></div>';

            return html;
        },

        updateControl: function(name, value) {
            if (this.state.selectedSection === null) return;
            var ctrl = this.state.controls[this.state.selectedSection].controls[this.state.selectedControl];

            if (['options', 'condition', 'fields'].includes(name)) {
                try { value = JSON.parse(value); } catch(e) { return; }
            } else if (name === 'size_units' || name === 'allowed_dimensions') {
                value = value.split(',').map(function(s) { return s.trim(); });
            } else if (['responsive', 'alpha', 'show_external', 'show_nofollow'].includes(name)) {
                value = $(event.target).is(':checked');
            } else if (['min', 'max', 'step'].includes(name)) {
                value = value ? parseFloat(value) : undefined;
            }

            ctrl[name] = value;
            this.state.isDirty = true;
            this.renderControls();
        },

        showControlPicker: function(sectionIndex) {
            var html = '<div class="ewb-modal ewb-modal-lg"><div class="ewb-modal-header"><h2>Add Control</h2><button type="button" class="ewb-modal-close">&times;</button></div><div class="ewb-modal-body">';

            var groups = {
                'Basic': ['text', 'textarea', 'wysiwyg', 'number'],
                'Selection': ['select', 'switcher', 'choose'],
                'Media': ['image', 'gallery', 'icon'],
                'Advanced': ['color', 'slider', 'dimensions', 'url'],
                'Style': ['typography', 'border', 'background', 'box_shadow'],
                'Structure': ['repeater']
            };

            Object.keys(groups).forEach(function(group) {
                html += '<div class="ewb-control-picker-group"><h4>' + group + '</h4><div class="ewb-control-picker-grid">';
                groups[group].forEach(function(type) {
                    var info = EWB.controlTypes[type];
                    html += '<button type="button" class="ewb-control-type-btn" data-type="' + type + '" data-section="' + sectionIndex + '">' +
                        '<i class="dashicons dashicons-' + info.icon + '"></i><span>' + info.label + '</span></button>';
                });
                html += '</div></div>';
            });

            html += '</div></div>';
            this.openModal(html);

            var self = this;
            $('.ewb-control-type-btn').on('click', function() {
                var type = $(this).data('type');
                var si = $(this).data('section');
                if (!self.state.controls[si].controls) self.state.controls[si].controls = [];

                var ctrl = { type: type, name: type + '_' + Date.now(), label: EWB.controlTypes[type].label };
                if (type === 'select') ctrl.options = { '': 'Select...' };
                if (type === 'slider') { ctrl.min = 0; ctrl.max = 100; ctrl.size_units = ['px']; }
                if (type === 'switcher') ctrl.return_value = 'yes';

                self.state.controls[si].controls.push(ctrl);
                self.state.isDirty = true;
                self.renderControls();
                self.closeModal();
                self.selectControl(si, self.state.controls[si].controls.length - 1);
            });
        },

        showModal: function(type, data) {
            var html = '<div class="ewb-modal"><div class="ewb-modal-header"><h2>' + (data.section ? 'Edit' : 'Add') + ' Section</h2><button type="button" class="ewb-modal-close">&times;</button></div>' +
                '<form id="ewb-section-form"><div class="ewb-modal-body">' +
                '<div class="ewb-form-group"><label class="ewb-form-label">Section Name</label>' +
                '<input type="text" name="name" value="' + EWB.esc(data.section?.name || 'section_' + Date.now()) + '" class="ewb-form-input" required></div>' +
                '<div class="ewb-form-group"><label class="ewb-form-label">Label</label>' +
                '<input type="text" name="label" value="' + EWB.esc(data.section?.label || 'New Section') + '" class="ewb-form-input" required></div>' +
                '<div class="ewb-form-group"><label class="ewb-form-label">Tab</label>' +
                '<select name="tab" class="ewb-form-select"><option value="content"' + (data.section?.tab !== 'style' ? ' selected' : '') + '>Content</option>' +
                '<option value="style"' + (data.section?.tab === 'style' ? ' selected' : '') + '>Style</option></select></div>' +
                '</div><div class="ewb-modal-footer">' +
                '<button type="button" class="ewb-btn ewb-modal-close">Cancel</button>' +
                '<button type="submit" class="ewb-btn ewb-btn-primary">' + (data.section ? 'Update' : 'Add') + '</button></div></form></div>';

            this.openModal(html);

            var self = this;
            $('#ewb-section-form').on('submit', function(e) {
                e.preventDefault();
                var formData = { name: $(this).find('[name="name"]').val(), label: $(this).find('[name="label"]').val(), tab: $(this).find('[name="tab"]').val() };

                if (data.index >= 0) {
                    self.state.controls[data.index] = Object.assign(self.state.controls[data.index], formData);
                } else {
                    self.state.controls.push({ type: 'section', name: formData.name, label: formData.label, tab: formData.tab, controls: [] });
                }

                self.state.isDirty = true;
                self.renderControls();
                self.closeModal();
            });
        },

        openModal: function(html) {
            $('body').append('<div class="ewb-modal-overlay">' + html + '</div>');
            setTimeout(function() { $('.ewb-modal-overlay').addClass('active'); }, 10);
            $('.ewb-modal-close').on('click', function() { EWB.closeModal(); });
            $('.ewb-modal-overlay').on('click', function(e) { if ($(e.target).is('.ewb-modal-overlay')) EWB.closeModal(); });
        },

        closeModal: function() {
            $('.ewb-modal-overlay').removeClass('active');
            setTimeout(function() { $('.ewb-modal-overlay').remove(); }, 200);
        },

        // Data Source
        renderDataSourceFields: function() {
            var $fields = $('.ewb-datasource-fields');
            var type = this.state.dataSource.type;

            if (!type) {
                $fields.html('<p style="color:#646970;font-size:12px;margin:0;">Select a data source above.</p>');
                return;
            }

            var schema = this.dataSourceSchemas[type] || [];
            var config = this.state.dataSource.config;
            var html = '';

            schema.forEach(function(field) {
                var val = config[field.name] !== undefined ? config[field.name] : (field.default || '');
                html += '<div class="ewb-form-group"><label class="ewb-form-label">' + field.label + '</label>';

                if (field.type === 'select') {
                    html += '<select name="' + field.name + '" class="ewb-form-select">';
                    Object.keys(field.options).forEach(function(k) {
                        html += '<option value="' + k + '"' + (val == k ? ' selected' : '') + '>' + field.options[k] + '</option>';
                    });
                    html += '</select>';
                } else if (field.type === 'number') {
                    html += '<input type="number" name="' + field.name + '" value="' + val + '" class="ewb-form-input"' + (field.min !== undefined ? ' min="' + field.min + '"' : '') + (field.max !== undefined ? ' max="' + field.max + '"' : '') + '>';
                } else {
                    html += '<input type="text" name="' + field.name + '" value="' + EWB.esc(val) + '" class="ewb-form-input"' + (field.placeholder ? ' placeholder="' + field.placeholder + '"' : '') + '>';
                }

                if (field.hint) html += '<span class="ewb-form-hint">' + field.hint + '</span>';
                html += '</div>';
            });

            html += '<button type="button" class="ewb-btn ewb-btn-sm ewb-test-datasource" style="margin-top:8px;">Test Data Source</button>' +
                '<div class="ewb-datasource-results" style="display:none;"></div>';

            $fields.html(html);
        },

        testDataSource: function() {
            var $results = $('.ewb-datasource-results');
            $results.html('<div class="ewb-spinner"></div>').show();

            this.ajax('ewb_test_datasource', { type: this.state.dataSource.type, config: JSON.stringify(this.state.dataSource.config) }, function(res) {
                if (res.success) {
                    $results.html('<pre>' + JSON.stringify(res.data.items.slice(0, 3), null, 2) + '</pre><p style="font-size:10px;color:#646970;margin:8px 0 0;">Showing ' + Math.min(3, res.data.total) + ' of ' + res.data.total + '</p>');
                } else {
                    $results.html('<span style="color:#d63638;">' + (res.data?.message || 'Error') + '</span>');
                }
            });
        },

        // Template Mode Toggle (Visual/Code)
        switchTemplateMode: function(mode) {
            var $toggle = $('.ewb-template-mode-toggle');
            var $codeEditors = $('.ewb-template-tabs, .ewb-template-panes');
            var $visualCanvas = $('#ewb-visual-canvas');

            $toggle.find('button').removeClass('active');
            $toggle.find('button[data-mode="' + mode + '"]').addClass('active');

            if (mode === 'visual') {
                // Switch to visual mode
                $codeEditors.hide();
                $visualCanvas.show();

                // Activate visual canvas
                if (window.ewbVisualCanvas) {
                    window.ewbVisualCanvas.activate();
                }

                this.state.templateMode = 'visual';
            } else {
                // Switch to code mode
                $visualCanvas.hide();
                $codeEditors.show();

                // Deactivate visual canvas
                if (window.ewbVisualCanvas) {
                    window.ewbVisualCanvas.deactivate();
                }

                // Force layout update on visible Monaco editor
                var activeTab = $('.ewb-template-tab.active').data('tab') || 'html';
                if (this.editors[activeTab] && this.editors[activeTab].layout) {
                    setTimeout(function() { EWB.editors[activeTab].layout(); }, 10);
                }

                this.state.templateMode = 'code';
            }
        },

        // Save & Preview
        save: function() {
            var self = this;
            // Sync Monaco editor values to textareas (only if Monaco loaded)
            if (this.monacoLoaded) {
                Object.keys(this.editors).forEach(function(k) {
                    if (self.editors[k]) {
                        var textarea = document.getElementById('template_' + k);
                        if (textarea && self.editors[k].getValue) {
                            textarea.value = self.editors[k].getValue();
                        }
                    }
                });
            }
            $('#widget_controls').val(JSON.stringify(this.state.controls, null, 2));

            if (!this.state.widget.name || !this.state.widget.title) {
                this.toast('Name and title required', 'error');
                return;
            }

            var $btn = $('#ewb-save-widget').prop('disabled', true).text('Saving...');

            $.ajax({
                url: wposEwb.ajaxUrl,
                type: 'POST',
                data: $('#ewb-widget-form').serialize() + '&action=ewb_save_widget&nonce=' + wposEwb.nonce,
                success: function(res) {
                    $btn.prop('disabled', false).text(self.state.widget.id ? 'Save' : 'Create');
                    if (res.success) {
                        self.toast(res.data.message, 'success');
                        self.state.isDirty = false;
                        if (res.data.redirect && !self.state.widget.id) window.location.href = res.data.redirect;
                        else self.state.widget.id = res.data.widget_id;
                    } else {
                        self.toast(res.data?.message || 'Save failed', 'error');
                    }
                },
                error: function() { $btn.prop('disabled', false).text('Save'); self.toast('Request failed', 'error'); }
            });
        },

        preview: function() {
            var self = this;
            // Sync Monaco editor values to textareas (only if Monaco loaded)
            if (this.monacoLoaded) {
                Object.keys(this.editors).forEach(function(k) {
                    if (self.editors[k]) {
                        var textarea = document.getElementById('template_' + k);
                        if (textarea && self.editors[k].getValue) {
                            textarea.value = self.editors[k].getValue();
                        }
                    }
                });
            }

            var $content = $('.ewb-preview-content').html('<div class="ewb-preview-loading"><div class="ewb-spinner"></div></div>');

            this.ajax('ewb_preview_widget', {
                template_html: $('#template_html').val(),
                template_css: $('#template_css').val(),
                template_js: $('#template_js').val(),
                params: '{}'
            }, function(res) {
                if (res.success) $content.html(res.data.html);
                else $content.html('<div class="ewb-preview-error">' + (res.data?.message || 'Preview failed') + '</div>');
            });
        },

        // Widget List
        initWidgetList: function() {
            var self = this;

            $('.ewb-seed-widgets').on('click', function(e) {
                e.preventDefault();
                var $btn = $(this).prop('disabled', true).text('Installing...');
                self.ajax('ewb_seed_widgets', {}, function(res) {
                    $btn.prop('disabled', false).text('Install 10 Sample Widgets');
                    if (res.success) {
                        self.toast(res.data.message, 'success');
                        setTimeout(function() { location.reload(); }, 1500);
                    } else {
                        self.toast(res.data?.message || 'Failed', 'error');
                    }
                });
            });

            $('.ewb-delete-widget').on('click', function(e) {
                e.preventDefault();
                if (!confirm('Delete this widget?')) return;
                var $btn = $(this);
                self.ajax('ewb_delete_widget', { widget_id: $btn.data('id') }, function(res) {
                    if (res.success) $btn.closest('tr').fadeOut(function() { $(this).remove(); });
                });
            });

            $('.ewb-duplicate-widget').on('click', function(e) {
                e.preventDefault();
                var $btn = $(this).prop('disabled', true);
                self.ajax('ewb_duplicate_widget', { widget_id: $btn.data('id') }, function(res) {
                    $btn.prop('disabled', false);
                    if (res.success && res.data.redirect) window.location.href = res.data.redirect;
                });
            });

            $('.ewb-toggle-widget').on('click', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var newActive = $btn.data('active') != '1';
                self.ajax('ewb_toggle_widget', { widget_id: $btn.data('id'), active: newActive ? 1 : 0 }, function(res) {
                    if (res.success) {
                        $btn.data('active', newActive ? '1' : '0').text(newActive ? 'Deactivate' : 'Activate');
                        var $status = $btn.closest('tr').find('.ewb-status');
                        $status.removeClass('ewb-status-active ewb-status-inactive').addClass(newActive ? 'ewb-status-active' : 'ewb-status-inactive').text(newActive ? 'Active' : 'Inactive');
                    }
                });
            });
        },

        // Helpers
        ajax: function(action, data, callback) {
            $.ajax({
                url: wposEwb.ajaxUrl,
                type: 'POST',
                data: $.extend({ action: action, nonce: wposEwb.nonce }, data),
                success: callback,
                error: function() { callback({ success: false }); }
            });
        },

        toast: function(msg, type) {
            var $container = $('.ewb-toast-container');
            if (!$container.length) { $container = $('<div class="ewb-toast-container"></div>'); $('body').append($container); }
            var $toast = $('<div class="ewb-toast ' + (type || '') + '">' + msg + '<button type="button" class="ewb-toast-close">&times;</button></div>');
            $container.append($toast);
            setTimeout(function() { $toast.fadeOut(function() { $(this).remove(); }); }, 4000);
            $toast.find('.ewb-toast-close').on('click', function() { $toast.remove(); });
        },

        esc: function(str) {
            if (typeof str !== 'string') return str;
            return str.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
        },

        // Control type definitions
        controlTypes: {
            text: { icon: 'editor-textcolor', label: 'Text' },
            textarea: { icon: 'text', label: 'Textarea' },
            wysiwyg: { icon: 'editor-paragraph', label: 'WYSIWYG' },
            number: { icon: 'calculator', label: 'Number' },
            select: { icon: 'menu-alt', label: 'Select' },
            switcher: { icon: 'controls-repeat', label: 'Switcher' },
            choose: { icon: 'forms', label: 'Choose' },
            image: { icon: 'format-image', label: 'Image' },
            gallery: { icon: 'images-alt2', label: 'Gallery' },
            icon: { icon: 'star-filled', label: 'Icon' },
            color: { icon: 'art', label: 'Color' },
            slider: { icon: 'leftright', label: 'Slider' },
            dimensions: { icon: 'editor-expand', label: 'Dimensions' },
            url: { icon: 'admin-links', label: 'URL' },
            typography: { icon: 'editor-bold', label: 'Typography' },
            border: { icon: 'editor-table', label: 'Border' },
            background: { icon: 'format-image', label: 'Background' },
            box_shadow: { icon: 'editor-contract', label: 'Box Shadow' },
            repeater: { icon: 'list-view', label: 'Repeater' }
        },

        // Data source schemas (post types loaded dynamically from wposEwb.postTypes)
        dataSourceSchemas: {
            posts: [
                { name: 'post_type', type: 'select', label: 'Post Type', options: (typeof wposEwb !== 'undefined' && wposEwb.postTypes) ? wposEwb.postTypes : { post: 'Posts', page: 'Pages' }, default: 'post' },
                { name: 'posts_per_page', type: 'number', label: 'Limit', default: 10, min: 1, max: 100 },
                { name: 'orderby', type: 'select', label: 'Order By', options: { date: 'Date', title: 'Title', rand: 'Random', menu_order: 'Menu Order', modified: 'Modified', comment_count: 'Comments' }, default: 'date' },
                { name: 'order', type: 'select', label: 'Order', options: { DESC: 'Descending', ASC: 'Ascending' }, default: 'DESC' },
                { name: 'category', type: 'text', label: 'Category Slug', placeholder: 'news,featured', hint: 'Comma-separated slugs' },
                { name: 'tag', type: 'text', label: 'Tag Slug', placeholder: 'featured', hint: 'Comma-separated slugs' },
                { name: 'post__in', type: 'text', label: 'Include IDs', placeholder: '1,2,3', hint: 'Specific post IDs' },
                { name: 'post__not_in', type: 'text', label: 'Exclude IDs', placeholder: '4,5', hint: 'Exclude these IDs' },
                { name: 'meta_key', type: 'text', label: 'Meta Key', hint: 'For meta ordering' },
                { name: 'author', type: 'text', label: 'Author ID', hint: 'Filter by author' }
            ],
            users: [
                { name: 'role', type: 'select', label: 'Role', options: { '': 'All Roles', administrator: 'Administrator', editor: 'Editor', author: 'Author', contributor: 'Contributor', subscriber: 'Subscriber' } },
                { name: 'number', type: 'number', label: 'Limit', default: 10, min: 1, max: 100 },
                { name: 'orderby', type: 'select', label: 'Order By', options: { display_name: 'Display Name', registered: 'Registration', post_count: 'Post Count', ID: 'ID' }, default: 'display_name' },
                { name: 'order', type: 'select', label: 'Order', options: { ASC: 'Ascending', DESC: 'Descending' }, default: 'ASC' },
                { name: 'include', type: 'text', label: 'Include IDs', placeholder: '1,2,3' },
                { name: 'exclude', type: 'text', label: 'Exclude IDs', placeholder: '4,5' },
                { name: 'meta_key', type: 'text', label: 'Meta Key', hint: 'Filter by user meta' },
                { name: 'meta_value', type: 'text', label: 'Meta Value' }
            ],
            terms: [
                { name: 'taxonomy', type: 'text', label: 'Taxonomy', default: 'category', hint: 'category, post_tag, product_cat, etc.' },
                { name: 'number', type: 'number', label: 'Limit', default: 10, min: 0, max: 100, hint: '0 for all' },
                { name: 'orderby', type: 'select', label: 'Order By', options: { name: 'Name', count: 'Count', id: 'ID', slug: 'Slug', term_group: 'Term Group' }, default: 'name' },
                { name: 'order', type: 'select', label: 'Order', options: { ASC: 'Ascending', DESC: 'Descending' }, default: 'ASC' },
                { name: 'hide_empty', type: 'select', label: 'Hide Empty', options: { '1': 'Yes', '0': 'No' }, default: '1' },
                { name: 'parent', type: 'text', label: 'Parent ID', hint: '0 for top-level only' },
                { name: 'include', type: 'text', label: 'Include IDs', placeholder: '1,2,3' },
                { name: 'exclude', type: 'text', label: 'Exclude IDs', placeholder: '4,5' }
            ],
            menu: [
                { name: 'menu', type: 'text', label: 'Menu', hint: 'Menu ID, slug, or name' },
                { name: 'depth', type: 'number', label: 'Depth', default: 0, min: 0, max: 10, hint: '0 for all levels' }
            ],
            options: [
                { name: 'option_name', type: 'text', label: 'Option Name', hint: 'WordPress option name' },
                { name: 'acf_field', type: 'text', label: 'ACF Field', hint: 'ACF options page field' },
                { name: 'post_id', type: 'text', label: 'Post ID', hint: 'For ACF post fields (leave empty for options page)' }
            ],
            rest_api: [
                { name: 'endpoint', type: 'text', label: 'API Endpoint', placeholder: 'https://api.example.com/data' },
                { name: 'method', type: 'select', label: 'Method', options: { GET: 'GET', POST: 'POST' }, default: 'GET' },
                { name: 'headers', type: 'text', label: 'Headers', placeholder: 'Authorization: Bearer xxx', hint: 'One per line or JSON' },
                { name: 'body', type: 'text', label: 'Body', hint: 'For POST requests (JSON)' },
                { name: 'json_path', type: 'text', label: 'JSON Path', placeholder: 'data.items', hint: 'Path to extract from response' },
                { name: 'cache_ttl', type: 'number', label: 'Cache (sec)', default: 300, min: 0, hint: '0 to disable' }
            ],
            repeater: [
                { name: 'control_name', type: 'text', label: 'Repeater Control', hint: 'Name of repeater control to use as source' }
            ]
        }
    };

    $(document).ready(function() { EWB.init(); });

})(jQuery);
