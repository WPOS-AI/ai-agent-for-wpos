/**
 * EWB Gutenberg Blocks
 *
 * Dynamically registers all EWB widgets as Gutenberg blocks.
 * Uses ServerSideRender for preview and InspectorControls for settings.
 *
 * @package WPOS
 */

(function(wp) {
    'use strict';

    const { registerBlockType } = wp.blocks;
    const { createElement: el, Fragment, useState, useEffect } = wp.element;
    const { InspectorControls, useBlockProps } = wp.blockEditor;
    const { PanelBody, Spinner, Placeholder } = wp.components;
    const ServerSideRender = wp.serverSideRender;

    // Ensure we have the localized data
    if (typeof ewbGutenberg === 'undefined') {
        console.error('EWB Gutenberg: Missing configuration data');
        return;
    }

    const { blocks, restUrl, nonce, category, i18n } = ewbGutenberg;
    const blockNamespace = ewbGutenberg.namespace || category;
    // Pre-rename namespace still saved in existing post content (see BlockNames.php).
    const legacyNamespace = ewbGutenberg.legacyNamespace || '';

    /**
     * Build the Edit component for a block
     *
     * @param {Object} blockConfig Block configuration from PHP
     * @return {Function} Edit component
     */
    function createEditComponent(blockConfig) {
        return function Edit(props) {
            const { attributes, setAttributes, isSelected } = props;
            const blockProps = useBlockProps({
                className: 'ewb-gutenberg-block ewb-widget-' + blockConfig.name,
            });

            const [isLoading, setIsLoading] = useState(true);
            const [error, setError] = useState(null);
            // Debounced attributes for ServerSideRender (500ms delay)
            const [debouncedAttributes, setDebouncedAttributes] = useState(attributes);

            // Debounce attributes changes to prevent excessive API calls
            useEffect(function() {
                const timeoutId = setTimeout(function() {
                    setDebouncedAttributes(attributes);
                }, 500); // 500ms debounce delay

                // Cleanup timeout on unmount or when attributes change again
                return function() {
                    clearTimeout(timeoutId);
                };
            }, [JSON.stringify(attributes)]);

            // Reset loading state when debounced attributes change
            useEffect(function() {
                setIsLoading(true);
                setError(null);
            }, [JSON.stringify(debouncedAttributes)]);

            return el(
                Fragment,
                null,
                // Inspector Controls (sidebar)
                el(
                    InspectorControls,
                    null,
                    el(
                        EwbControlsPanel,
                        {
                            controls: blockConfig.controls,
                            attributes: attributes,
                            setAttributes: setAttributes,
                        }
                    )
                ),
                // Block Preview
                el(
                    'div',
                    blockProps,
                    el(
                        ServerSideRender,
                        {
                            block: blockNamespace + '/' + blockConfig.name,
                            attributes: debouncedAttributes, // Use debounced attributes
                            httpMethod: 'POST',
                            urlQueryArgs: { _wpnonce: nonce },
                            LoadingResponsePlaceholder: function() {
                                return el(
                                    Placeholder,
                                    {
                                        icon: 'admin-generic',
                                        label: blockConfig.title,
                                    },
                                    el(Spinner)
                                );
                            },
                            ErrorResponsePlaceholder: function(errorProps) {
                                return el(
                                    Placeholder,
                                    {
                                        icon: 'warning',
                                        label: i18n.widgetError,
                                    },
                                    el('p', null, errorProps.response?.errorMsg || i18n.noPreview)
                                );
                            },
                            EmptyResponsePlaceholder: function() {
                                return el(
                                    Placeholder,
                                    {
                                        icon: 'admin-generic',
                                        label: blockConfig.title,
                                    },
                                    el('p', null, i18n.noPreview)
                                );
                            },
                        }
                    )
                )
            );
        };
    }

    /**
     * EWB Controls Panel Component
     * Renders all controls for a block in the Inspector sidebar
     */
    function EwbControlsPanel(props) {
        const { controls, attributes, setAttributes } = props;

        if (!controls || !controls.length) {
            return null;
        }

        // Group controls by section
        const sections = groupControlsBySection(controls);

        return el(
            Fragment,
            null,
            sections.map(function(section, index) {
                return el(
                    PanelBody,
                    {
                        key: section.name || 'section-' + index,
                        title: section.label || 'Settings',
                        initialOpen: index === 0,
                    },
                    section.controls.map(function(control) {
                        return renderControl(control, attributes, setAttributes);
                    })
                );
            })
        );
    }

    /**
     * Group controls by section
     *
     * @param {Array} controls Control definitions
     * @return {Array} Grouped sections
     */
    function groupControlsBySection(controls) {
        // Check if controls are already grouped (have nested controls property)
        const hasNestedControls = controls.some(function(control) {
            return (control.type === 'section' || control.component === 'PanelBody') &&
                   control.controls && Array.isArray(control.controls);
        });

        // If already grouped, return them as-is
        if (hasNestedControls) {
            return controls.map(function(control) {
                if (control.type === 'section' || control.component === 'PanelBody') {
                    return {
                        name: control.name,
                        label: control.label,
                        controls: control.controls || []
                    };
                }
                return null;
            }).filter(function(section) {
                return section !== null;
            });
        }

        // Otherwise, group flat controls into sections (legacy behavior)
        const sections = [];
        let currentSection = { name: 'general', label: 'General', controls: [] };

        controls.forEach(function(control) {
            if (control.type === 'section' || control.component === 'PanelBody') {
                // Start a new section
                if (currentSection.controls.length > 0) {
                    sections.push(currentSection);
                }
                currentSection = {
                    name: control.name || 'section-' + sections.length,
                    label: control.label || 'Settings',
                    controls: [],
                };
            } else if (control.component !== 'Heading' && control.component !== 'Divider') {
                // Add control to current section
                currentSection.controls.push(control);
            }
        });

        // Push the last section
        if (currentSection.controls.length > 0) {
            sections.push(currentSection);
        }

        // If no sections were created, create a default one
        if (sections.length === 0) {
            sections.push({
                name: 'general',
                label: 'General',
                controls: controls.filter(function(c) {
                    return c.component !== 'PanelBody' && c.component !== 'Heading' && c.component !== 'Divider';
                }),
            });
        }

        return sections;
    }

    /**
     * Render a single control
     *
     * @param {Object} control Control definition
     * @param {Object} attributes Current block attributes
     * @param {Function} setAttributes Attribute setter
     * @return {Element} Control element
     */
    function renderControl(control, attributes, setAttributes) {
        const { name, type, component, label, help, options, condition } = control;

        // Check condition
        if (condition && !checkCondition(condition, attributes)) {
            return null;
        }

        const value = attributes[name];
        const onChange = function(newValue) {
            const update = {};
            update[name] = newValue;
            setAttributes(update);
        };

        // Map to appropriate component
        switch (component) {
            case 'TextControl':
                return renderTextControl(control, value, onChange);

            case 'TextareaControl':
                return renderTextareaControl(control, value, onChange);

            case 'NumberControl':
                return renderNumberControl(control, value, onChange);

            case 'SelectControl':
            case 'ComboboxControl':
                return renderSelectControl(control, value, onChange);

            case 'ToggleControl':
                return renderToggleControl(control, value, onChange);

            case 'ColorControl':
                return renderColorControl(control, value, onChange);

            case 'MediaControl':
                return renderMediaControl(control, value, onChange);

            case 'GalleryControl':
                return renderGalleryControl(control, value, onChange);

            case 'SliderControl':
                return renderSliderControl(control, value, onChange);

            case 'LinkControl':
                return renderLinkControl(control, value, onChange);

            case 'DimensionsControl':
                return renderDimensionsControl(control, value, onChange);

            case 'GapsControl':
                return renderGapsControl(control, value, onChange);

            case 'ButtonGroup':
                return renderButtonGroup(control, value, onChange);

            case 'RadioControl':
                return renderRadioControl(control, value, onChange);

            case 'TypographyControl':
                return renderTypographyControl(control, value, onChange);

            case 'RepeaterControl':
                return renderRepeaterControl(control, value, onChange);

            case 'BorderControl':
                return renderBorderControl(control, value, onChange);

            case 'RichText':
                return renderRichTextControl(control, value, onChange);

            case 'PositionControl':
                return renderPositionControl(control, value, onChange);

            default:
                // Fallback to text control
                if (type === 'text' || type === 'hidden') {
                    return renderTextControl(control, value, onChange);
                }
                return null;
        }
    }

    /**
     * Check if condition is met
     *
     * @param {Object} condition Condition object
     * @param {Object} attributes Current attributes
     * @return {boolean} Whether condition is met
     */
    function checkCondition(condition, attributes) {
        for (var key in condition) {
            if (condition.hasOwnProperty(key)) {
                var expectedValue = condition[key];
                var actualValue = attributes[key];

                // Handle array of possible values
                if (Array.isArray(expectedValue)) {
                    if (expectedValue.indexOf(actualValue) === -1) {
                        return false;
                    }
                } else if (actualValue !== expectedValue) {
                    return false;
                }
            }
        }
        return true;
    }

    // =========================================================================
    // Control Renderers
    // =========================================================================

    /**
     * Text Control
     */
    function renderTextControl(control, value, onChange) {
        const { TextControl } = wp.components;
        return el(TextControl, {
            key: control.name,
            label: control.label,
            help: control.help,
            value: value || '',
            onChange: onChange,
            placeholder: control.placeholder,
        });
    }

    /**
     * Textarea Control
     */
    function renderTextareaControl(control, value, onChange) {
        const { TextareaControl } = wp.components;
        return el(TextareaControl, {
            key: control.name,
            label: control.label,
            help: control.help,
            value: value || '',
            onChange: onChange,
            placeholder: control.placeholder,
            rows: control.rows || 4,
        });
    }

    /**
     * Number Control
     */
    function renderNumberControl(control, value, onChange) {
        const { __experimentalNumberControl: NumberControl, TextControl } = wp.components;
        const Component = NumberControl || TextControl;

        return el(Component, {
            key: control.name,
            label: control.label,
            help: control.help,
            value: value || '',
            onChange: function(newVal) {
                onChange(NumberControl ? newVal : parseFloat(newVal) || 0);
            },
            min: control.min,
            max: control.max,
            step: control.step || 1,
            type: NumberControl ? undefined : 'number',
        });
    }

    /**
     * Select Control
     */
    function renderSelectControl(control, value, onChange) {
        const { SelectControl } = wp.components;
        return el(SelectControl, {
            key: control.name,
            label: control.label,
            help: control.help,
            value: value || '',
            options: control.options || [],
            onChange: onChange,
            multiple: control.multiple,
        });
    }

    /**
     * Toggle Control (Switcher)
     */
    function renderToggleControl(control, value, onChange) {
        const { ToggleControl } = wp.components;
        return el(ToggleControl, {
            key: control.name,
            label: control.label,
            help: control.help,
            checked: !!value,
            onChange: onChange,
        });
    }

    /**
     * Color Control
     */
    function renderColorControl(control, value, onChange) {
        const { ColorPalette, ColorPicker, BaseControl, Dropdown, Button } = wp.components;
        const colors = wp.data.select('core/block-editor')?.getSettings()?.colors || [];

        return el(
            BaseControl,
            {
                key: control.name,
                label: control.label,
                help: control.help,
            },
            el(
                Dropdown,
                {
                    renderToggle: function(toggleProps) {
                        return el(
                            Button,
                            {
                                onClick: toggleProps.onToggle,
                                'aria-expanded': toggleProps.isOpen,
                                style: {
                                    backgroundColor: value || '#fff',
                                    width: '36px',
                                    height: '36px',
                                    borderRadius: '4px',
                                    border: '1px solid #ccc',
                                },
                            }
                        );
                    },
                    renderContent: function() {
                        return el(
                            Fragment,
                            null,
                            colors.length > 0 && el(ColorPalette, {
                                colors: colors,
                                value: value,
                                onChange: onChange,
                                clearable: true,
                            }),
                            el(ColorPicker, {
                                color: value,
                                onChangeComplete: function(color) {
                                    onChange(color.hex);
                                },
                                enableAlpha: control.enableAlpha,
                            })
                        );
                    },
                }
            )
        );
    }

    /**
     * Media Control (Image)
     */
    function renderMediaControl(control, value, onChange) {
        const { MediaUpload, MediaUploadCheck } = wp.blockEditor;
        const { Button, BaseControl } = wp.components;

        const imageUrl = value?.url || '';
        const imageId = value?.id || 0;

        return el(
            BaseControl,
            {
                key: control.name,
                label: control.label,
                help: control.help,
            },
            el(
                MediaUploadCheck,
                null,
                el(
                    MediaUpload,
                    {
                        onSelect: function(media) {
                            onChange({
                                id: media.id,
                                url: media.url,
                            });
                        },
                        allowedTypes: control.allowedTypes || ['image'],
                        value: imageId,
                        render: function(renderProps) {
                            return el(
                                'div',
                                { className: 'ewb-media-control' },
                                imageUrl ? el(
                                    Fragment,
                                    null,
                                    el('img', {
                                        src: imageUrl,
                                        style: { maxWidth: '100%', marginBottom: '8px' },
                                    }),
                                    el(
                                        Button,
                                        {
                                            variant: 'secondary',
                                            onClick: renderProps.open,
                                            style: { marginRight: '8px' },
                                        },
                                        'Replace'
                                    ),
                                    el(
                                        Button,
                                        {
                                            variant: 'link',
                                            isDestructive: true,
                                            onClick: function() {
                                                onChange({ id: 0, url: '' });
                                            },
                                        },
                                        'Remove'
                                    )
                                ) : el(
                                    Button,
                                    {
                                        variant: 'secondary',
                                        onClick: renderProps.open,
                                    },
                                    'Select Image'
                                )
                            );
                        },
                    }
                )
            )
        );
    }

    /**
     * Gallery Control
     */
    function renderGalleryControl(control, value, onChange) {
        const { MediaUpload, MediaUploadCheck } = wp.blockEditor;
        const { Button, BaseControl } = wp.components;

        const images = value || [];

        return el(
            BaseControl,
            {
                key: control.name,
                label: control.label,
                help: control.help,
            },
            el(
                MediaUploadCheck,
                null,
                el(
                    MediaUpload,
                    {
                        onSelect: function(media) {
                            onChange(media.map(function(m) {
                                return { id: m.id, url: m.url };
                            }));
                        },
                        allowedTypes: control.allowedTypes || ['image'],
                        multiple: true,
                        gallery: true,
                        value: images.map(function(img) { return img.id; }),
                        render: function(renderProps) {
                            return el(
                                'div',
                                { className: 'ewb-gallery-control' },
                                images.length > 0 && el(
                                    'div',
                                    { style: { display: 'flex', flexWrap: 'wrap', gap: '4px', marginBottom: '8px' } },
                                    images.map(function(img, index) {
                                        return el('img', {
                                            key: index,
                                            src: img.url,
                                            style: { width: '60px', height: '60px', objectFit: 'cover' },
                                        });
                                    })
                                ),
                                el(
                                    Button,
                                    {
                                        variant: 'secondary',
                                        onClick: renderProps.open,
                                    },
                                    images.length > 0 ? 'Edit Gallery' : 'Add Gallery'
                                ),
                                images.length > 0 && el(
                                    Button,
                                    {
                                        variant: 'link',
                                        isDestructive: true,
                                        onClick: function() { onChange([]); },
                                        style: { marginLeft: '8px' },
                                    },
                                    'Clear'
                                )
                            );
                        },
                    }
                )
            )
        );
    }

    /**
     * Slider/Range Control
     */
    function renderSliderControl(control, value, onChange) {
        const { RangeControl, SelectControl, Flex, FlexItem } = wp.components;

        const size = typeof value === 'object' ? (value.size || 0) : (value || 0);
        const unit = typeof value === 'object' ? (value.unit || 'px') : 'px';
        const units = control.units || ['px', 'em', 'rem', '%'];

        return el(
            'div',
            { key: control.name, className: 'ewb-slider-control' },
            el(RangeControl, {
                label: control.label,
                help: control.help,
                value: size,
                onChange: function(newSize) {
                    onChange({ size: newSize, unit: unit });
                },
                min: control.min || 0,
                max: control.max || 100,
                step: control.step || 1,
            }),
            units.length > 1 && el(
                SelectControl,
                {
                    value: unit,
                    options: units.map(function(u) {
                        return { value: u, label: u };
                    }),
                    onChange: function(newUnit) {
                        onChange({ size: size, unit: newUnit });
                    },
                    style: { width: '70px', marginTop: '-16px' },
                }
            )
        );
    }

    /**
     * Link Control
     */
    function renderLinkControl(control, value, onChange) {
        const { __experimentalLinkControl: LinkControl } = wp.blockEditor;
        const { TextControl, ToggleControl, BaseControl } = wp.components;

        const url = typeof value === 'object' ? (value.url || '') : (value || '');
        const isExternal = typeof value === 'object' ? (value.is_external || false) : false;
        const nofollow = typeof value === 'object' ? (value.nofollow || false) : false;

        // Use experimental LinkControl if available, otherwise fallback
        if (LinkControl) {
            return el(
                BaseControl,
                {
                    key: control.name,
                    label: control.label,
                    help: control.help,
                },
                el(LinkControl, {
                    value: { url: url, opensInNewTab: isExternal },
                    onChange: function(link) {
                        onChange({
                            url: link.url || '',
                            is_external: link.opensInNewTab || false,
                            nofollow: nofollow,
                        });
                    },
                    settings: [
                        {
                            id: 'opensInNewTab',
                            title: 'Open in new tab',
                        },
                    ],
                })
            );
        }

        // Fallback for older WordPress
        return el(
            'div',
            { key: control.name, className: 'ewb-link-control' },
            el(TextControl, {
                label: control.label,
                help: control.help,
                value: url,
                onChange: function(newUrl) {
                    onChange({
                        url: newUrl,
                        is_external: isExternal,
                        nofollow: nofollow,
                    });
                },
                placeholder: 'https://',
            }),
            control.showExternal !== false && el(ToggleControl, {
                label: 'Open in new tab',
                checked: isExternal,
                onChange: function(newExternal) {
                    onChange({
                        url: url,
                        is_external: newExternal,
                        nofollow: nofollow,
                    });
                },
            }),
            control.showNofollow && el(ToggleControl, {
                label: 'Add nofollow',
                checked: nofollow,
                onChange: function(newNofollow) {
                    onChange({
                        url: url,
                        is_external: isExternal,
                        nofollow: newNofollow,
                    });
                },
            })
        );
    }

    /**
     * Dimensions Control (Box Control)
     */
    function renderDimensionsControl(control, value, onChange) {
        const { __experimentalBoxControl: BoxControl } = wp.components;
        const { TextControl, SelectControl, ToggleControl, Flex, FlexItem, BaseControl } = wp.components;

        const dimensions = value || { top: '', right: '', bottom: '', left: '', unit: 'px', isLinked: true };
        const sides = control.sides || ['top', 'right', 'bottom', 'left'];
        const units = control.units || ['px', 'em', 'rem', '%'];

        // Use experimental BoxControl if available
        if (BoxControl) {
            return el(
                BaseControl,
                {
                    key: control.name,
                    label: control.label,
                    help: control.help,
                },
                el(BoxControl, {
                    values: {
                        top: dimensions.top + dimensions.unit,
                        right: dimensions.right + dimensions.unit,
                        bottom: dimensions.bottom + dimensions.unit,
                        left: dimensions.left + dimensions.unit,
                    },
                    onChange: function(newValues) {
                        // Parse values back to numbers
                        const parseValue = function(val) {
                            return parseFloat(val) || '';
                        };
                        onChange({
                            top: parseValue(newValues.top),
                            right: parseValue(newValues.right),
                            bottom: parseValue(newValues.bottom),
                            left: parseValue(newValues.left),
                            unit: dimensions.unit,
                            isLinked: dimensions.isLinked,
                        });
                    },
                    units: units.map(function(u) {
                        return { value: u, label: u };
                    }),
                    sides: sides,
                })
            );
        }

        // Fallback implementation
        return el(
            'div',
            { key: control.name, className: 'ewb-dimensions-control' },
            el(BaseControl, { label: control.label }),
            el(
                Flex,
                { gap: 2, wrap: true },
                sides.map(function(side) {
                    return el(
                        FlexItem,
                        { key: side },
                        el(TextControl, {
                            label: side.charAt(0).toUpperCase() + side.slice(1),
                            value: dimensions[side] || '',
                            onChange: function(newVal) {
                                var update = Object.assign({}, dimensions);
                                update[side] = newVal;
                                onChange(update);
                            },
                            type: 'number',
                            style: { width: '70px' },
                        })
                    );
                })
            ),
            el(SelectControl, {
                value: dimensions.unit,
                options: units.map(function(u) {
                    return { value: u, label: u };
                }),
                onChange: function(newUnit) {
                    onChange(Object.assign({}, dimensions, { unit: newUnit }));
                },
                style: { width: '80px', marginTop: '8px' },
            })
        );
    }

    /**
     * Gaps Control (Row/Column spacing)
     */
    function renderGapsControl(control, value, onChange) {
        const { TextControl, SelectControl, BaseControl, Flex, FlexItem } = wp.components;

        const gaps = value || { row: '', column: '', unit: 'px', isLinked: true };
        const units = control.units || ['px', 'em', 'rem', '%'];

        return el(
            BaseControl,
            {
                key: control.name,
                label: control.label,
                help: control.help,
            },
            el(
                Flex,
                { gap: 2 },
                el(
                    FlexItem,
                    null,
                    el(TextControl, {
                        label: 'Row',
                        type: 'number',
                        value: gaps.row,
                        onChange: function(newValue) {
                            const updated = Object.assign({}, gaps, { row: newValue });
                            if (gaps.isLinked) {
                                updated.column = newValue;
                            }
                            onChange(updated);
                        },
                    })
                ),
                el(
                    FlexItem,
                    null,
                    el(TextControl, {
                        label: 'Column',
                        type: 'number',
                        value: gaps.column,
                        disabled: gaps.isLinked,
                        onChange: function(newValue) {
                            onChange(Object.assign({}, gaps, { column: newValue }));
                        },
                    })
                ),
                el(
                    FlexItem,
                    { style: { width: '80px' } },
                    el(SelectControl, {
                        label: 'Unit',
                        value: gaps.unit,
                        options: units.map(function(u) {
                            return { value: u, label: u };
                        }),
                        onChange: function(newUnit) {
                            onChange(Object.assign({}, gaps, { unit: newUnit }));
                        },
                    })
                )
            )
        );
    }

    /**
     * Button Group (Choose)
     */
    function renderButtonGroup(control, value, onChange) {
        const { ButtonGroup, Button, BaseControl } = wp.components;

        return el(
            BaseControl,
            {
                key: control.name,
                label: control.label,
                help: control.help,
            },
            el(
                ButtonGroup,
                null,
                (control.options || []).map(function(option) {
                    return el(
                        Button,
                        {
                            key: option.value,
                            variant: value === option.value ? 'primary' : 'secondary',
                            onClick: function() { onChange(option.value); },
                        },
                        option.label
                    );
                })
            )
        );
    }

    /**
     * Radio Control
     */
    function renderRadioControl(control, value, onChange) {
        const { RadioControl } = wp.components;

        return el(RadioControl, {
            key: control.name,
            label: control.label,
            help: control.help,
            selected: value || '',
            options: control.options || [],
            onChange: onChange,
        });
    }

    /**
     * Typography Control
     */
    function renderTypographyControl(control, value, onChange) {
        const {
            FontSizePicker,
            __experimentalFontFamilyControl: FontFamilyControl,
        } = wp.blockEditor;
        const { SelectControl, RangeControl, BaseControl, Flex, FlexItem } = wp.components;

        const typography = value || {};
        const fontSizes = wp.data.select('core/block-editor')?.getSettings()?.fontSizes || [];

        const fontWeights = [
            { value: '', label: 'Default' },
            { value: '100', label: 'Thin (100)' },
            { value: '200', label: 'Extra Light (200)' },
            { value: '300', label: 'Light (300)' },
            { value: '400', label: 'Normal (400)' },
            { value: '500', label: 'Medium (500)' },
            { value: '600', label: 'Semi Bold (600)' },
            { value: '700', label: 'Bold (700)' },
            { value: '800', label: 'Extra Bold (800)' },
            { value: '900', label: 'Black (900)' },
        ];

        const textTransforms = [
            { value: '', label: 'Default' },
            { value: 'none', label: 'None' },
            { value: 'capitalize', label: 'Capitalize' },
            { value: 'uppercase', label: 'Uppercase' },
            { value: 'lowercase', label: 'Lowercase' },
        ];

        const update = function(key, newValue) {
            var updated = Object.assign({}, typography);
            updated[key] = newValue;
            onChange(updated);
        };

        return el(
            'div',
            { key: control.name, className: 'ewb-typography-control' },
            el(BaseControl, { label: control.label }),

            // Font Size
            el(FontSizePicker, {
                fontSizes: fontSizes,
                value: typography.font_size,
                onChange: function(size) { update('font_size', size); },
            }),

            // Font Weight
            el(SelectControl, {
                label: 'Font Weight',
                value: typography.font_weight || '',
                options: fontWeights,
                onChange: function(weight) { update('font_weight', weight); },
            }),

            // Line Height
            el(RangeControl, {
                label: 'Line Height',
                value: parseFloat(typography.line_height) || 1.5,
                onChange: function(height) { update('line_height', height); },
                min: 0.5,
                max: 3,
                step: 0.1,
            }),

            // Letter Spacing
            el(RangeControl, {
                label: 'Letter Spacing (px)',
                value: parseFloat(typography.letter_spacing) || 0,
                onChange: function(spacing) { update('letter_spacing', spacing); },
                min: -5,
                max: 20,
                step: 0.1,
            }),

            // Text Transform
            el(SelectControl, {
                label: 'Text Transform',
                value: typography.text_transform || '',
                options: textTransforms,
                onChange: function(transform) { update('text_transform', transform); },
            })
        );
    }

    /**
     * Repeater Control
     */
    function renderRepeaterControl(control, value, onChange) {
        const { Button, BaseControl, Card, CardBody, CardHeader, Flex, FlexItem, Icon } = wp.components;

        const items = value || [];
        const fields = control.fields || [];

        const addItem = function() {
            var newItem = {};
            fields.forEach(function(field) {
                newItem[field.name] = field.default || '';
            });
            onChange([].concat(items, [newItem]));
        };

        const removeItem = function(index) {
            var updated = items.filter(function(_, i) { return i !== index; });
            onChange(updated);
        };

        const updateItem = function(index, fieldName, fieldValue) {
            var updated = items.map(function(item, i) {
                if (i === index) {
                    var newItem = Object.assign({}, item);
                    newItem[fieldName] = fieldValue;
                    return newItem;
                }
                return item;
            });
            onChange(updated);
        };

        const moveItem = function(fromIndex, toIndex) {
            if (toIndex < 0 || toIndex >= items.length) return;
            var updated = [].concat(items);
            var item = updated.splice(fromIndex, 1)[0];
            updated.splice(toIndex, 0, item);
            onChange(updated);
        };

        return el(
            'div',
            { key: control.name, className: 'ewb-repeater-control' },
            el(BaseControl, { label: control.label, help: control.help }),

            items.map(function(item, index) {
                var title = control.titleField && item[control.titleField]
                    ? item[control.titleField]
                    : 'Item ' + (index + 1);

                return el(
                    Card,
                    { key: index, size: 'small', style: { marginBottom: '8px' } },
                    el(
                        CardHeader,
                        null,
                        el(
                            Flex,
                            { align: 'center' },
                            el(FlexItem, { isBlock: true }, el('strong', null, title)),
                            el(
                                FlexItem,
                                null,
                                el(
                                    Button,
                                    {
                                        icon: 'arrow-up-alt2',
                                        size: 'small',
                                        onClick: function() { moveItem(index, index - 1); },
                                        disabled: index === 0,
                                    }
                                ),
                                el(
                                    Button,
                                    {
                                        icon: 'arrow-down-alt2',
                                        size: 'small',
                                        onClick: function() { moveItem(index, index + 1); },
                                        disabled: index === items.length - 1,
                                    }
                                ),
                                el(
                                    Button,
                                    {
                                        icon: 'trash',
                                        size: 'small',
                                        isDestructive: true,
                                        onClick: function() { removeItem(index); },
                                    }
                                )
                            )
                        )
                    ),
                    el(
                        CardBody,
                        null,
                        fields.map(function(field) {
                            var fieldValue = item[field.name];
                            var fieldOnChange = function(newVal) {
                                updateItem(index, field.name, newVal);
                            };
                            return renderControl(field, { [field.name]: fieldValue }, function(update) {
                                fieldOnChange(update[field.name]);
                            });
                        })
                    )
                );
            }),

            el(
                Button,
                {
                    variant: 'secondary',
                    onClick: addItem,
                    icon: 'plus',
                },
                'Add Item'
            )
        );
    }

    /**
     * Border Control
     */
    function renderBorderControl(control, value, onChange) {
        const { __experimentalBorderControl: BorderControl } = wp.components;
        const { RangeControl, SelectControl, BaseControl, Flex, FlexItem } = wp.components;

        const border = value || { width: '', style: 'solid', color: '' };

        const borderStyles = [
            { value: 'none', label: 'None' },
            { value: 'solid', label: 'Solid' },
            { value: 'dashed', label: 'Dashed' },
            { value: 'dotted', label: 'Dotted' },
            { value: 'double', label: 'Double' },
        ];

        // Use experimental BorderControl if available
        if (BorderControl) {
            return el(
                BaseControl,
                {
                    key: control.name,
                    label: control.label,
                    help: control.help,
                },
                el(BorderControl, {
                    value: border,
                    onChange: onChange,
                })
            );
        }

        // Fallback
        const update = function(key, newValue) {
            var updated = Object.assign({}, border);
            updated[key] = newValue;
            onChange(updated);
        };

        return el(
            'div',
            { key: control.name, className: 'ewb-border-control' },
            el(BaseControl, { label: control.label }),
            el(RangeControl, {
                label: 'Width',
                value: parseInt(border.width) || 0,
                onChange: function(w) { update('width', w + 'px'); },
                min: 0,
                max: 20,
            }),
            el(SelectControl, {
                label: 'Style',
                value: border.style || 'solid',
                options: borderStyles,
                onChange: function(s) { update('style', s); },
            }),
            renderColorControl(
                { name: control.name + '_color', label: 'Color' },
                border.color,
                function(c) { update('color', c); }
            )
        );
    }

    /**
     * Position Control
     */
    function renderPositionControl(control, value, onChange) {
        const { SelectControl, RangeControl, __experimentalNumberControl: NumberControl, BaseControl } = wp.components;
        const { Fragment } = wp.element;

        // Initialize value if null
        const position = value || {
            type: 'relative',
            top: null,
            right: null,
            bottom: null,
            left: null,
            z_index: null
        };

        const update = function(key, newValue) {
            var updated = Object.assign({}, position);
            updated[key] = newValue;
            onChange(updated);
        };

        return el(
            Fragment,
            { key: control.name },
            el(SelectControl, {
                label: control.label || 'Position',
                help: control.help,
                value: position.type || 'relative',
                options: [
                    { label: 'Static', value: 'static' },
                    { label: 'Relative', value: 'relative' },
                    { label: 'Absolute', value: 'absolute' },
                    { label: 'Fixed', value: 'fixed' },
                    { label: 'Sticky', value: 'sticky' },
                ],
                onChange: function(v) { update('type', v); },
            }),
            // Show offset controls only if not static
            position.type !== 'static' && el(
                'div',
                { style: { marginTop: '12px' } },
                el(BaseControl, { label: 'Offsets' }),
                el('div', { style: { display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '8px' } },
                    el(RangeControl, {
                        label: 'Top',
                        value: parseInt(position.top) || 0,
                        onChange: function(v) { update('top', v + 'px'); },
                        min: -1000,
                        max: 1000,
                    }),
                    el(RangeControl, {
                        label: 'Right',
                        value: parseInt(position.right) || 0,
                        onChange: function(v) { update('right', v + 'px'); },
                        min: -1000,
                        max: 1000,
                    }),
                    el(RangeControl, {
                        label: 'Bottom',
                        value: parseInt(position.bottom) || 0,
                        onChange: function(v) { update('bottom', v + 'px'); },
                        min: -1000,
                        max: 1000,
                    }),
                    el(RangeControl, {
                        label: 'Left',
                        value: parseInt(position.left) || 0,
                        onChange: function(v) { update('left', v + 'px'); },
                        min: -1000,
                        max: 1000,
                    })
                ),
                el(NumberControl || TextControl, {
                    label: 'Z-Index',
                    value: position.z_index || '',
                    onChange: function(v) { update('z_index', v); },
                    min: -999,
                    max: 999,
                })
            )
        );
    }

    /**
     * Rich Text Control (WYSIWYG)
     */
    function renderRichTextControl(control, value, onChange) {
        const { RichText } = wp.blockEditor;

        return el(
            'div',
            { key: control.name, className: 'ewb-richtext-control' },
            el('label', { style: { display: 'block', marginBottom: '4px' } }, control.label),
            el(RichText, {
                tagName: 'div',
                value: value || '',
                onChange: onChange,
                placeholder: control.placeholder || 'Enter content...',
                style: {
                    border: '1px solid #ccc',
                    padding: '8px',
                    minHeight: '100px',
                    backgroundColor: '#fff',
                },
            }),
            control.help && el('p', { className: 'components-base-control__help' }, control.help)
        );
    }

    // =========================================================================
    // Block Registration
    // =========================================================================

    /**
     * Register all EWB blocks
     */
    blocks.forEach(function(blockConfig) {
        const blockName = blockNamespace + '/' + blockConfig.name;
        const settings = {
            apiVersion: 3,
            title: blockConfig.title,
            icon: blockConfig.icon,
            category: category,
            keywords: ['ewb', 'widget', blockConfig.name],
            attributes: Object.assign({}, blockConfig.attributes, {
                _ewbWidgetId: {
                    type: 'number',
                    default: blockConfig.widgetId,
                },
            }),
            supports: {
                html: false,
                anchor: true,
                className: true,
                align: ['wide', 'full'],
            },
            edit: createEditComponent(blockConfig),
            save: function() {
                // Dynamic block - rendered server-side
                return null;
            },
        };
        registerBlockType(blockName, settings);

        // Same block under its pre-rename name, so existing posts keep
        // editing; hidden from the inserter.
        if (legacyNamespace && legacyNamespace !== blockNamespace) {
            registerBlockType(legacyNamespace + '/' + blockConfig.name, Object.assign({}, settings, {
                supports: Object.assign({}, settings.supports, { inserter: false }),
            }));
        }
    });

})(window.wp);
