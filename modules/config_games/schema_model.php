<?php
/**
 * The one reader of schema_server_config.xml for the game XML editor.
 *
 * The schema is parsed here once into a small model: for every type its attributes, its child
 * tags (in the order the schema declares them, with how many times each may appear) and the
 * limits of its text value. Everything else works from this model:
 *   - config_games_normalize_order() puts the children of every tag in the schema's order,
 *   - config_games_tag_skeleton() builds the starting XML of a tag that is added,
 *   - config_games_schema_json() gives the browser the same model for templates and live checks.
 *
 * Model of a type:
 *   simple:  array('k' => 'simple', 'base' => 'string', 'enum' => array(...), 'minLength' => 1, ...)
 *   complex: array('k' => 'complex', 'o' => 'sequence'|'all'|'choice'|'',
 *                  'c' => array(array('n' => name, 't' => type, 'min' => 0, 'max' => null)),
 *                  'a' => array(array('n' => name, 't' => type, 'req' => false, 'def' => null)),
 *                  'x' => type of the text inside the tag, or null when the tag holds only tags)
 * 'max' => null means unbounded.
 */

const CONFIG_GAMES_XSD_NS = 'http://www.w3.org/2001/XMLSchema';

/** Facets read from a simple type, with the key they get in the model. */
function config_games_schema_facets(): array
{
    return array('minLength' => 'minLength', 'maxLength' => 'maxLength', 'length' => 'length', 'pattern' => 'pattern',
        'minInclusive' => 'minInclusive', 'maxInclusive' => 'maxInclusive', 'minExclusive' => 'minExclusive', 'maxExclusive' => 'maxExclusive');
}

function config_games_schema_type_name(string $name): string
{
    return preg_replace('/^xs:/', '', $name);
}

function config_games_schema_read_simple(DOMXPath $xpath, DOMElement $node): array
{
    $type = array('k' => 'simple', 'base' => 'string', 'enum' => array());
    $restriction = $xpath->query('xs:restriction', $node)->item(0);
    if ($restriction === null) {
        return $type;
    }
    $type['base'] = config_games_schema_type_name($restriction->getAttribute('base'));
    foreach ($xpath->query('xs:enumeration', $restriction) as $value) {
        $type['enum'][] = $value->getAttribute('value');
    }
    foreach (config_games_schema_facets() as $facet => $key) {
        $found = $xpath->query('xs:' . $facet, $restriction)->item(0);
        if ($found !== null) {
            $type[$key] = $found->getAttribute('value');
        }
    }
    return $type;
}

function config_games_schema_read_children(DOMXPath $xpath, DOMElement $node, array &$type): void
{
    foreach (array('sequence', 'all', 'choice') as $compositor) {
        $group = $xpath->query('xs:' . $compositor, $node)->item(0);
        if ($group === null) {
            continue;
        }
        $type['o'] = $compositor;
        $groupMax = $group->getAttribute('maxOccurs') === 'unbounded';
        foreach ($xpath->query('xs:element', $group) as $element) {
            $min = $element->hasAttribute('minOccurs') ? (int)$element->getAttribute('minOccurs') : 1;
            $max = $element->hasAttribute('maxOccurs') ? $element->getAttribute('maxOccurs') : '1';
            $type['c'][] = array(
                'n' => $element->getAttribute('name'),
                't' => config_games_schema_type_name($element->getAttribute('type')),
                'min' => $compositor === 'choice' ? 0 : $min,
                'max' => ($groupMax || $max === 'unbounded') ? null : (int)$max,
            );
        }
    }
}

function config_games_schema_read_attributes(DOMXPath $xpath, DOMElement $node, array &$type): void
{
    foreach ($xpath->query('xs:attribute | xs:simpleContent/xs:extension/xs:attribute', $node) as $attribute) {
        $type['a'][] = array(
            'n' => $attribute->getAttribute('name'),
            't' => config_games_schema_type_name($attribute->getAttribute('type')),
            'req' => $attribute->getAttribute('use') === 'required',
            'def' => $attribute->hasAttribute('default') ? $attribute->getAttribute('default') : null,
        );
    }
}

function config_games_schema_read_complex(DOMXPath $xpath, DOMElement $node): array
{
    $type = array('k' => 'complex', 'o' => '', 'c' => array(), 'a' => array(), 'x' => null);
    $extension = $xpath->query('xs:simpleContent/xs:extension', $node)->item(0);
    if ($extension !== null) {
        $type['x'] = config_games_schema_type_name($extension->getAttribute('base'));
    }
    config_games_schema_read_children($xpath, $node, $type);
    config_games_schema_read_attributes($xpath, $node, $type);
    return $type;
}

/** All types of the schema by name, plus the built-in types they use. */
function config_games_schema_types(): array
{
    static $types = null;
    if ($types !== null) {
        return $types;
    }
    $doc = new DOMDocument();
    $doc->load(XML_SCHEMA);
    $xpath = new DOMXPath($doc);
    $xpath->registerNamespace('xs', CONFIG_GAMES_XSD_NS);
    $types = array();
    foreach ($xpath->query('/xs:schema/xs:simpleType') as $node) {
        $types[$node->getAttribute('name')] = config_games_schema_read_simple($xpath, $node);
    }
    foreach ($xpath->query('/xs:schema/xs:complexType') as $node) {
        $types[$node->getAttribute('name')] = config_games_schema_read_complex($xpath, $node);
    }
    // Built-in types (string, positiveInteger ...) are used by name; they have no facets of their own.
    $used = array();
    foreach ($types as $type) {
        foreach (array_merge($type['c'] ?? array(), $type['a'] ?? array()) as $part) {
            $used[] = $part['t'];
        }
        $used[] = $type['x'] ?? 'string';
        $used[] = $type['base'] ?? 'string';
    }
    foreach ($used as $name) {
        if ($name !== '' && !isset($types[$name])) {
            $types[$name] = array('k' => 'simple', 'base' => $name, 'enum' => array());
        }
    }
    return $types;
}

function config_games_schema_type(string $name): ?array
{
    return config_games_schema_types()[$name] ?? null;
}

/** Name of the type of the game_config root element. */
function config_games_schema_root_type(): string
{
    return 'server_config_type';
}

/** Name of the type of <os><windows> and <os><linux>. */
function config_games_schema_platform_type(): string
{
    return 'os_platform_type';
}

/** The child entry (name, type, min, max) of a complex type, or null. */
function config_games_schema_child(string $typeName, string $child): ?array
{
    foreach (config_games_schema_type($typeName)['c'] ?? array() as $entry) {
        if ($entry['n'] === $child) {
            return $entry;
        }
    }
    return null;
}

/** Child tag names of a type in the order the schema declares them. */
function config_games_schema_child_names(string $typeName): array
{
    return array_column(config_games_schema_type($typeName)['c'] ?? array(), 'n');
}

/** True for a tag that holds other tags or attributes, false for a plain text value. */
function config_games_schema_is_container(string $typeName): bool
{
    $type = config_games_schema_type($typeName);
    return $type !== null && $type['k'] === 'complex' && ($type['c'] || $type['a']);
}

/**
 * Type of the tag at the end of an editor setting path: 'game_name', 'cli_params' or
 * 'os/linux/cli_params'. Null when the schema does not know the tag.
 */
function config_games_schema_setting_type(string $path): ?string
{
    $parts = explode('/', $path);
    $tag = end($parts);
    $owner = count($parts) === 3 ? config_games_schema_platform_type() : config_games_schema_root_type();
    $entry = config_games_schema_child($owner, $tag);
    return $entry === null ? null : $entry['t'];
}

/**
 * Puts the children of every tag in the order the schema declares (sequence and all). Tags that
 * may come in any order (choice) are left as the user arranged them, and tags the schema does not
 * know stay right behind the tag that came before them. Whitespace and comments stay where they
 * are, only the tags swap places. Returns true when something moved.
 */
function config_games_normalize_order(DOMDocument $dom): bool
{
    return config_games_normalize_element($dom->documentElement, config_games_schema_root_type());
}

function config_games_normalize_element(DOMElement $element, string $typeName): bool
{
    $type = config_games_schema_type($typeName);
    if ($type === null || $type['k'] !== 'complex') {
        return false;
    }
    $children = array();
    foreach ($element->childNodes as $child) {
        if ($child instanceof DOMElement) {
            $children[] = $child;
        }
    }
    $moved = false;
    if (in_array($type['o'], array('sequence', 'all'), true)) {
        $moved = config_games_sort_children($element, $children, array_flip(array_column($type['c'], 'n')));
    }
    foreach ($children as $child) {
        $entry = config_games_schema_child($typeName, $child->tagName);
        if ($entry !== null && config_games_normalize_element($child, $entry['t'])) {
            $moved = true;
        }
    }
    return $moved;
}

/** Reorders the child tags to follow $rank (tag name => position). Returns true when they moved. */
function config_games_sort_children(DOMElement $parent, array $children, array $rank): bool
{
    $keyed = array();
    $last = 0;
    foreach ($children as $position => $child) {
        $last = $rank[$child->tagName] ?? $last;
        $keyed[] = array($last, $position, $child);
    }
    usort($keyed, function ($a, $b) { return $a[0] <=> $b[0] ?: $a[1] <=> $b[1]; });
    $sorted = array_column($keyed, 2);
    if ($sorted === $children) {
        return false;
    }
    // Put a marker where each tag was, then fill the markers in the new order.
    $markers = array();
    foreach ($children as $child) {
        $marker = $parent->ownerDocument->createComment('');
        $parent->insertBefore($marker, $child);
        $parent->removeChild($child);
        $markers[] = $marker;
    }
    foreach ($sorted as $position => $child) {
        $parent->replaceChild($child, $markers[$position]);
    }
    return true;
}

/**
 * Builds the starting tag for a type: the required attributes and the required child tags, empty.
 * A required attribute whose type does not accept an empty value starts with its documented example.
 */
function config_games_skeleton_element(DOMDocument $doc, string $name, string $typeName): DOMElement
{
    $element = $doc->createElement($name);
    $type = config_games_schema_type($typeName);
    if ($type === null || $type['k'] !== 'complex') {
        return $element;
    }
    $hints = function_exists('config_games_hints') ? config_games_hints() : array();
    foreach ($type['a'] as $attribute) {
        if ($attribute['req']) {
            $example = $hints[$name . '@' . $attribute['n']]['example'] ?? '';
            $element->setAttribute($attribute['n'], $example);
        }
    }
    foreach ($type['c'] as $child) {
        for ($count = 0; $count < $child['min']; $count++) {
            $element->appendChild(config_games_skeleton_element($doc, $child['n'], $child['t']));
        }
    }
    return $element;
}

/**
 * XML to start from for a tag that holds tags or attributes, or null when its value is plain text.
 * $path is the editor setting path, so the right type is used for game level and per-OS tags.
 */
function config_games_tag_skeleton(string $path): ?string
{
    $typeName = config_games_schema_setting_type($path);
    if ($typeName === null || !config_games_schema_is_container($typeName)) {
        return null;
    }
    $parts = explode('/', $path);
    $doc = new DOMDocument();
    $doc->formatOutput = true;
    return $doc->saveXML(config_games_skeleton_element($doc, end($parts), $typeName));
}

/** Tags allowed inside an <os> platform block, in schema order. */
function config_games_platform_tags(): array
{
    return config_games_schema_child_names(config_games_schema_platform_type());
}

/**
 * What the browser needs: every type of the schema, the type of the game_config root and of the
 * platform blocks, and the hint and example of every tag and attribute. JSON_HEX_* keeps it safe
 * inside a script tag.
 */
function config_games_schema_json(): string
{
    return json_encode(array(
        'types' => config_games_schema_types(),
        'root' => config_games_schema_root_type(),
        'platform' => config_games_schema_platform_type(),
        'hints' => config_games_hints(),
    ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES);
}
