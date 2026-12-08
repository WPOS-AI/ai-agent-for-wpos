<?php
/**
 * Allowlist SVG sanitiser for every SVG the plugin writes to the uploads
 * directory (PG-046).
 *
 * WHY: WordPress core refuses SVG uploads because an SVG is a document, not an
 * image: opened directly (the Media Library's "View" link, a link sent to an
 * admin) it runs its <script>, on* handlers and javascript: links on the
 * site's own origin. The plugin's media routes deliberately allow SVG for
 * icons, so every SVG they store must be cleaned first, or an Author with
 * `upload_files` (or an agent fed a hostile URL) can store a payload that
 * takes over the first administrator who opens it.
 *
 * The rule is an allowlist: only SVG-namespace elements and attributes known
 * to be inert survive. Everything else is either dropped quietly (editor
 * metadata such as Inkscape/Sodipodi nodes, comments, unknown attributes) or
 * dropped AND recorded as a threat (scripts, event handlers, foreignObject,
 * HTML, script-capable URLs, external references, processing instructions).
 * A document that cannot be parsed safely (DOCTYPE with entities or an
 * internal subset in any encoding, entity references, malformed XML, a root
 * that is not <svg>) is not sanitisable at all.
 *
 * Callers decide what a threat means: SvgUploadGuard rejects the upload for a
 * user without `unfiltered_html` and stores the cleaned copy for everyone else.
 *
 * Pure PHP + DOM, no WordPress, so it is unit-tested directly.
 *
 * @package WPOS\Security
 */

namespace WPOS\Security;

defined('ABSPATH') || exit;

final class SvgSanitizer
{
    public const SVG_NS   = 'http://www.w3.org/2000/svg';
    public const XLINK_NS = 'http://www.w3.org/1999/xlink';
    public const XML_NS   = 'http://www.w3.org/XML/1998/namespace';

    /** Larger inputs are refused rather than parsed (icons are a few KB). */
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** SVG elements that can never run script or load a document. Matched case-sensitively, as XML is. */
    private const ELEMENTS = [
        'a', 'circle', 'clipPath', 'defs', 'desc', 'ellipse',
        'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite', 'feConvolveMatrix',
        'feDiffuseLighting', 'feDisplacementMap', 'feDistantLight', 'feDropShadow', 'feFlood',
        'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feImage', 'feMerge',
        'feMergeNode', 'feMorphology', 'feOffset', 'fePointLight', 'feSpecularLighting',
        'feSpotLight', 'feTile', 'feTurbulence', 'filter', 'g', 'image', 'line',
        'linearGradient', 'marker', 'mask', 'path', 'pattern', 'polygon', 'polyline',
        'radialGradient', 'rect', 'stop', 'style', 'svg', 'switch', 'symbol', 'text',
        'textPath', 'title', 'tspan', 'use', 'view',
        // SMIL animation, kept for spinners; attributeName is checked below.
        'animate', 'animateMotion', 'animateTransform', 'mpath', 'set',
    ];

    /** Elements whose presence is an attack, not editor noise. */
    private const THREAT_ELEMENTS = [
        'script', 'foreignObject', 'iframe', 'embed', 'object', 'handler', 'listener',
        'html', 'body', 'meta', 'link', 'base', 'form', 'input', 'button', 'textarea',
    ];

    /** Non-namespaced attributes that are inert. Matched case-insensitively. */
    private const ATTRIBUTES = [
        // core / structure
        'id', 'class', 'style', 'lang', 'tabindex', 'role', 'focusable', 'version', 'baseprofile',
        'width', 'height', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr',
        'd', 'points', 'pathlength', 'viewbox', 'preserveaspectratio', 'transform', 'href',
        'gradientunits', 'gradienttransform', 'spreadmethod', 'offset', 'patternunits',
        'patterncontentunits', 'patterntransform', 'clippathunits', 'maskunits', 'maskcontentunits',
        'markerunits', 'markerwidth', 'markerheight', 'refx', 'refy', 'orient', 'viewtarget',
        'systemlanguage', 'requiredfeatures', 'requiredextensions', 'target', 'download', 'rel',
        'hreflang', 'type', 'media', 'title', 'zoomandpan',
        // text
        'dx', 'dy', 'rotate', 'textlength', 'lengthadjust', 'startoffset', 'method', 'spacing', 'side',
        // presentation attributes
        'alignment-baseline', 'baseline-shift', 'clip', 'clip-path', 'clip-rule', 'color',
        'color-interpolation', 'color-interpolation-filters', 'color-profile', 'color-rendering',
        'cursor', 'direction', 'display', 'dominant-baseline', 'enable-background', 'fill',
        'fill-opacity', 'fill-rule', 'filter', 'flood-color', 'flood-opacity', 'font-family',
        'font-size', 'font-size-adjust', 'font-stretch', 'font-style', 'font-variant', 'font-weight',
        'glyph-orientation-horizontal', 'glyph-orientation-vertical', 'image-rendering', 'kerning',
        'letter-spacing', 'lighting-color', 'marker-end', 'marker-mid', 'marker-start', 'mask',
        'mask-type', 'opacity', 'overflow', 'paint-order', 'pointer-events', 'shape-rendering',
        'stop-color', 'stop-opacity', 'stroke', 'stroke-dasharray', 'stroke-dashoffset',
        'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-opacity', 'stroke-width',
        'text-anchor', 'text-decoration', 'text-rendering', 'transform-origin', 'unicode-bidi',
        'vector-effect', 'visibility', 'word-spacing', 'writing-mode',
        // filters
        'in', 'in2', 'result', 'stddeviation', 'mode', 'operator', 'k1', 'k2', 'k3', 'k4', 'values',
        'tablevalues', 'slope', 'intercept', 'amplitude', 'exponent', 'radius', 'scale',
        'xchannelselector', 'ychannelselector', 'basefrequency', 'numoctaves', 'seed', 'stitchtiles',
        'kernelmatrix', 'kernelunitlength', 'order', 'divisor', 'bias', 'targetx', 'targety',
        'edgemode', 'preservealpha', 'surfacescale', 'diffuseconstant', 'specularconstant',
        'specularexponent', 'azimuth', 'elevation', 'z', 'pointsatx', 'pointsaty', 'pointsatz',
        'limitingconeangle', 'filterunits', 'primitiveunits', 'filterres',
        // animation timing (attributeName is checked separately)
        'attributename', 'attributetype', 'begin', 'dur', 'end', 'min', 'max', 'restart',
        'repeatcount', 'repeatdur', 'fill', 'calcmode', 'keytimes', 'keysplines', 'keypoints',
        'from', 'to', 'by', 'additive', 'accumulate', 'path',
    ];

    /** Attributes an animation may never target: changing these can introduce a script URL. */
    private const UNANIMATABLE = ['href', 'xlink:href', 'style', 'values', 'from', 'to', 'by', 'attributename'];

    /** Raster data: URIs an <image>/<feImage> may embed. Never data:image/svg+xml (a nested document). */
    private const DATA_IMAGE = '#\Adata:image/(png|jpe?g|gif|webp|avif|bmp);base64,[a-z0-9+/=\s]*\z#i';

    /** @var list<string> */
    private array $threats = [];

    /**
     * Sanitise an SVG document.
     *
     * @return array{ok:bool, svg:?string, threats:list<string>, error:?string}
     *   ok=false means it could not be sanitised (svg is null, error says why).
     *   ok=true with threats=[] means nothing dangerous was found.
     */
    public static function sanitize(string $svg): array
    {
        return (new self())->run($svg);
    }

    /** Does this filename name an SVG? */
    public static function isSvgFilename(string $filename): bool
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return $ext === 'svg' || $ext === 'svgz';
    }

    /** @return array{ok:bool, svg:?string, threats:list<string>, error:?string} */
    private function run(string $svg): array
    {
        if (strlen($svg) > self::MAX_BYTES) {
            return self::failure('The SVG is larger than ' . (self::MAX_BYTES >> 20) . ' MB.');
        }
        if (strncmp($svg, "\x1f\x8b", 2) === 0) {
            return self::failure('Compressed SVG (svgz) is not accepted; upload the plain .svg.');
        }
        // A UTF-8 BOM confuses nothing in libxml, but strip it so the output is stable.
        if (strncmp($svg, "\xEF\xBB\xBF", 3) === 0) {
            $svg = substr($svg, 3);
        }
        // Entities are the XXE / billion-laughs vector, and expanding them is the
        // only way to read a document that uses them, so such a document is refused.
        // A plain DOCTYPE (old Illustrator/W3C boilerplate) is fine and is dropped below.
        if (preg_match('/<!ENTITY/i', $svg)) {
            return self::failure('The SVG declares XML entities, which are not accepted. Re-export it without a DOCTYPE.');
        }
        if (trim($svg) === '') {
            return self::failure('The SVG is empty.');
        }
        if (!class_exists(\DOMDocument::class)) {
            // Fail closed: without ext-dom there is no safe way to clean it.
            return self::failure('This server has no PHP DOM extension, so SVG files cannot be sanitised.');
        }

        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        $doc->resolveExternals   = false;
        $doc->substituteEntities = false;
        $doc->validateOnParse    = false;

        $previous = libxml_use_internal_errors(true);
        try {
            // LIBXML_NONET: never fetch anything. No LIBXML_NOENT / DTDLOAD: entities
            // are never expanded and external DTDs never read.
            $loaded = $doc->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (!$loaded || !$doc->documentElement) {
            return self::failure('The SVG is not well-formed XML.');
        }

        $root = $doc->documentElement;
        if ($root->localName !== 'svg' || $root->namespaceURI !== self::SVG_NS) {
            return self::failure('The file is not an SVG image (the root element must be <svg xmlns="' . self::SVG_NS . '">).');
        }

        // The byte check above only sees ASCII-compatible encodings: a UTF-16
        // file hides "<!ENTITY" from it but libxml still reads the declaration.
        // Once the DOCTYPE is removed an entity reference reads as '' to the
        // attribute checks below, yet saveXML writes it back out ("javascript&colon;…"),
        // so refuse any declared entity, internal subset or entity reference here,
        // before the DOCTYPE goes. An external-only DOCTYPE (Illustrator's
        // svg11.dtd boilerplate) without references is still accepted.
        $doctype = $doc->doctype;
        if ($doctype !== null && (
            $doctype->entities->length > 0
            || $doctype->notations->length > 0
            || trim((string) $doctype->internalSubset) !== ''
        )) {
            return self::failure('The SVG declares XML entities, which are not accepted. Re-export it without a DOCTYPE.');
        }
        if (self::containsEntityReference($root)) {
            return self::failure('The SVG uses XML entity references, which are not accepted. Re-export it without a DOCTYPE.');
        }

        // Document-level children: DOCTYPE, comments, processing instructions.
        foreach (iterator_to_array($doc->childNodes) as $node) {
            if ($node === $root) {
                continue;
            }
            if ($node instanceof \DOMProcessingInstruction) {
                // An xml-stylesheet instruction can load XSLT or CSS from anywhere.
                $this->threat('processing instruction <?' . $node->target . '?>');
            }
            $doc->removeChild($node);
        }

        $this->cleanElement($root);

        $out = $doc->saveXML($root);
        if ($out === false || $out === '') {
            return self::failure('The SVG could not be serialised after cleaning.');
        }

        return ['ok' => true, 'svg' => $out, 'threats' => array_values(array_unique($this->threats)), 'error' => null];
    }

    private function cleanElement(\DOMElement $el): void
    {
        $this->cleanAttributes($el);

        foreach (iterator_to_array($el->childNodes) as $child) {
            if ($child instanceof \DOMElement) {
                if (!$this->isAllowedElement($child)) {
                    $el->removeChild($child);
                    continue;
                }
                if ($child->localName === 'style') {
                    $this->cleanStyleElement($child);
                    continue;
                }
                $this->cleanElement($child);
            } elseif ($child instanceof \DOMProcessingInstruction) {
                $this->threat('processing instruction <?' . $child->target . '?>');
                $el->removeChild($child);
            } elseif ($child instanceof \DOMComment || $child instanceof \DOMEntityReference) {
                $el->removeChild($child);
            } elseif ($child instanceof \DOMCdataSection) {
                // Same text, written escaped: a CDATA section holding "</text><img onerror>"
                // is inert in the browser's SVG parser but becomes markup if anything
                // later re-parses the file as HTML (mXSS).
                $el->replaceChild($el->ownerDocument->createTextNode($child->data), $child);
            }
            // Plain DOMText is inert outside <style>.
        }
    }

    /** Decide whether a child element stays; records a threat for dangerous ones. */
    private function isAllowedElement(\DOMElement $el): bool
    {
        $name = (string) $el->localName;
        if ($el->namespaceURI === self::SVG_NS && in_array($name, self::ELEMENTS, true)) {
            if (in_array($name, ['animate', 'animateMotion', 'animateTransform', 'set'], true)) {
                $target = strtolower(trim((string) $el->getAttribute('attributeName')));
                if ($target !== '' && (in_array($target, self::UNANIMATABLE, true) || str_starts_with($target, 'on') || str_ends_with($target, ':href'))) {
                    $this->threat('<' . $name . '> targeting "' . $target . '"');
                    return false;
                }
            }
            return true;
        }

        $lower = strtolower($name);
        // Illustrator writes an empty <foreignObject requiredExtensions="…Adobe…"/>
        // inside <switch>; with nothing in it there is nothing to run.
        if ($lower === 'foreignobject' && !$el->hasChildNodes()) {
            return false;
        }
        if ($lower === 'foreignobject' && trim((string) $el->textContent) === '' && $el->getElementsByTagName('*')->length === 0) {
            return false;
        }
        foreach (self::THREAT_ELEMENTS as $bad) {
            if ($lower === strtolower($bad)) {
                $this->threat('<' . $name . '>');
                return false;
            }
        }
        // Anything in the XHTML namespace is an attack surface (it renders as HTML).
        if ($el->namespaceURI === 'http://www.w3.org/1999/xhtml') {
            $this->threat('XHTML <' . $name . '>');
        }
        // Otherwise editor metadata (sodipodi:namedview, metadata/rdf, unknown SVG): drop quietly.
        return false;
    }

    private function cleanAttributes(\DOMElement $el): void
    {
        $element = (string) $el->localName;

        foreach (iterator_to_array($el->attributes) as $attr) {
            /** @var \DOMAttr $attr */
            $name  = strtolower((string) $attr->localName);
            $ns    = $attr->namespaceURI;
            $value = (string) $attr->value;

            if (str_starts_with($name, 'on')) {
                $this->threat('event handler ' . $attr->nodeName);
                $el->removeAttributeNode($attr);
                continue;
            }

            if ($ns === self::XLINK_NS) {
                if ($name === 'href') {
                    if (!$this->isSafeHref($element, $value)) {
                        $el->removeAttributeNode($attr);
                    }
                    continue;
                }
                if (in_array($name, ['title', 'show', 'actuate', 'type', 'role', 'arcrole'], true) && !$this->hasScriptUrl($value)) {
                    continue;
                }
                $el->removeAttributeNode($attr);
                continue;
            }

            if ($ns === self::XML_NS) {
                if (!in_array($name, ['space', 'lang'], true)) {
                    // xml:base would rebase every relative URL in the subtree.
                    $el->removeAttributeNode($attr);
                }
                continue;
            }

            if ($ns !== null && $ns !== '') {
                // inkscape:*, sodipodi:*, etc.
                $el->removeAttributeNode($attr);
                continue;
            }

            if ($name === 'href') {
                if (!$this->isSafeHref($element, $value)) {
                    $el->removeAttributeNode($attr);
                }
                continue;
            }

            $known = in_array($name, self::ATTRIBUTES, true)
                || str_starts_with($name, 'aria-')
                || str_starts_with($name, 'data-');
            if (!$known) {
                $el->removeAttributeNode($attr);
                continue;
            }

            if ($name === 'style') {
                if (!$this->isSafeCss($value)) {
                    $this->threat('unsafe style attribute');
                    $el->removeAttributeNode($attr);
                }
                continue;
            }

            if ($this->hasScriptUrl($value) || !$this->urlRefsAreLocal($value)) {
                $this->threat('unsafe value in ' . $attr->nodeName);
                $el->removeAttributeNode($attr);
            }
        }
    }

    /** <style>: keep only its text, and only when the CSS is inert. */
    private function cleanStyleElement(\DOMElement $style): void
    {
        foreach (iterator_to_array($style->attributes) as $attr) {
            /** @var \DOMAttr $attr */
            $n = strtolower((string) $attr->nodeName);
            if (!in_array($n, ['type', 'media', 'id', 'class'], true)) {
                if (str_starts_with($n, 'on')) {
                    $this->threat('event handler ' . $attr->nodeName);
                }
                $style->removeAttributeNode($attr);
            }
        }
        $css = '';
        foreach (iterator_to_array($style->childNodes) as $child) {
            if ($child instanceof \DOMText) { // includes DOMCdataSection
                $css .= $child->data;
                continue;
            }
            if ($child instanceof \DOMElement) {
                $this->threat('<' . $child->localName . '> inside <style>');
            }
            $style->removeChild($child);
        }
        if (!$this->isSafeCss($css)) {
            $this->threat('unsafe <style> content');
            $style->parentNode?->removeChild($style);
        }
    }

    /** Is this href/xlink:href value safe on this element? Records a threat when not. */
    private function isSafeHref(string $element, string $value): bool
    {
        $v = self::normaliseUrl($value);
        if ($v === '' || str_starts_with($v, '#')) {
            return true;
        }

        if ($element === 'image' || $element === 'feImage') {
            if (preg_match(self::DATA_IMAGE, $v)) {
                return true;
            }
            $this->threat('external or non-raster image reference on <' . $element . '>');
            return false;
        }

        if ($element === 'a') {
            if (preg_match('/\A([a-z][a-z0-9+.\-]*):/i', $v, $m)) {
                if (in_array(strtolower($m[1]), ['http', 'https', 'mailto', 'tel'], true)) {
                    return true;
                }
                $this->threat('link with ' . strtolower($m[1]) . ': URL');
                return false;
            }
            return true; // relative link
        }

        // use, textPath, mpath, gradients, patterns, filters: same-document only.
        // An external <use> can pull in a scripted document.
        $this->threat('external reference on <' . $element . '>');
        return false;
    }

    /** Lower-case, entity-free, whitespace/control-free form of a URL for scheme checks. */
    private static function normaliseUrl(string $value): string
    {
        $v = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // Browsers ignore ASCII whitespace and control characters inside a scheme.
        return (string) preg_replace('/[\x00-\x20\x7f]+/', '', $v);
    }

    private function hasScriptUrl(string $value): bool
    {
        return (bool) preg_match('/(java|vb|live)script:|data:(?!image\/(png|jpe?g|gif|webp|avif|bmp);)/i', self::normaliseUrl($value));
    }

    /** Every url(...) in a presentation value must point inside the document (fill="url(#g)"). */
    private function urlRefsAreLocal(string $value): bool
    {
        if (!preg_match_all('/url\s*\(\s*([\'"]?)\s*([^\'")]*)/i', $value, $m)) {
            return true;
        }
        foreach ($m[2] as $target) {
            if (!str_starts_with(trim($target), '#')) {
                return false;
            }
        }
        return true;
    }

    /** CSS (attribute or <style>) that can neither run script nor fetch anything external. */
    private function isSafeCss(string $css): bool
    {
        // Undo CSS escapes (\6a avascript, \:) and comments so they can't hide a keyword.
        $plain = (string) preg_replace_callback(
            '/\\\\([0-9a-f]{1,6})\s?|\\\\(.)/is',
            static function (array $m): string {
                if (($m[1] ?? '') === '') {
                    return $m[2];
                }
                // html_entity_decode rather than mb_chr: mbstring is optional on WP hosts.
                return html_entity_decode('&#' . (int) hexdec($m[1]) . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            },
            $css
        );
        $plain = (string) preg_replace('#/\*.*?\*/#s', '', $plain);
        $flat  = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $plain));

        foreach (['@import', 'expression(', 'behavior:', '-moz-binding', 'javascript:', 'vbscript:', '</', '<!'] as $bad) {
            if (str_contains($flat, $bad)) {
                return false;
            }
        }
        if (preg_match_all('/url\(([\'"]?)([^\'")]*)/', $flat, $m)) {
            foreach ($m[2] as $target) {
                if (!str_starts_with($target, '#') && !preg_match('#\Adata:image/(png|jpe?g|gif|webp|avif|bmp);base64,#', $target)) {
                    return false;
                }
            }
        }
        // image-set()/src() fetch without url().
        if (preg_match('/(image-set|src)\(\s*[\'"]/', $flat)) {
            return false;
        }
        return true;
    }

    /** Is there an entity reference anywhere in this subtree, including inside attribute values? */
    private static function containsEntityReference(\DOMNode $node): bool
    {
        if ($node instanceof \DOMEntityReference) {
            return true;
        }
        if ($node instanceof \DOMElement) {
            foreach ($node->attributes as $attr) {
                foreach ($attr->childNodes as $part) {
                    if ($part instanceof \DOMEntityReference) {
                        return true;
                    }
                }
            }
        }
        foreach ($node->childNodes as $child) {
            if (self::containsEntityReference($child)) {
                return true;
            }
        }
        return false;
    }

    private function threat(string $what): void
    {
        $this->threats[] = $what;
    }

    /** @return array{ok:false, svg:null, threats:list<string>, error:string} */
    private static function failure(string $error): array
    {
        return ['ok' => false, 'svg' => null, 'threats' => [], 'error' => $error];
    }
}
