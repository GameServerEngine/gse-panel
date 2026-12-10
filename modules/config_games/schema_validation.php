<?php
/**
 * Schema validation of a game XML with messages a person can act on.
 *
 * config_games_schema_problems() runs DOMDocument::schemaValidate and turns every libxml error into
 * array(message, path, node, attr, line):
 *   message  plain language ("<max_user_amount> must be a whole number greater than 0 (it is 'abc').")
 *   path     the editor setting it belongs to: 'game_name', 'cli_params' or 'os/linux/cli_params'
 *   node     the tag inside that setting, like 'cli_param[2]/name'; '' for the setting itself
 *   attr     the attribute the message is about, or ''
 * The editor page uses path and node to put the message under the right field.
 */

/** Names in a libxml list like "( a, b )" as "<a>, <b>"; a long list is cut short. */
function config_games_plain_tag_list(string $list): string
{
    $names = array();
    foreach (explode(',', $list) as $name) {
        $names[] = '<' . trim(preg_replace('/^\{[^}]*\}/', '', trim($name))) . '>';
    }
    $more = count($names) > 4 ? ' ...' : '';
    return implode(', ', array_slice($names, 0, 4)) . $more;
}

/** The schema type of a tag in a document: follow the tag names down from the root. Null when a tag is not in the schema. */
function config_games_element_type(DOMElement $element): ?string
{
    $names = array();
    for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
        array_unshift($names, $node->tagName);
    }
    $typeName = config_games_schema_root_type();
    foreach (array_slice($names, 1) as $name) {
        $entry = config_games_schema_child($typeName, $name);
        if ($entry === null) {
            return null;
        }
        $typeName = $entry['t'];
    }
    return $typeName;
}

/** Names of the required child tags a tag does not have yet, in schema order. */
function config_games_missing_required(DOMElement $element): array
{
    $typeName = config_games_element_type($element);
    $missing = array();
    foreach (config_games_schema_type((string)$typeName)['c'] ?? array() as $child) {
        $have = 0;
        foreach ($element->childNodes as $node) {
            $have += ($node instanceof DOMElement && $node->tagName === $child['n']) ? 1 : 0;
        }
        if ($have < $child['min']) {
            $missing[] = '<' . $child['n'] . '>';
        }
    }
    return $missing;
}

/**
 * Plain wording for the rest of a libxml schema message (after "Element 'x': ").
 * Returns null for the extra "not a valid value of type X" line libxml adds after a facet message.
 */
function config_games_plain_schema_message(string $tag, string $attr, string $rest): ?string
{
    $what = $attr === '' ? '<' . $tag . '>' : 'The ' . $attr . ' attribute of <' . $tag . '>';
    $rules = array(
        '/^This element is not expected\. Expected is (?:one of )?\( (.*) \)\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> is not allowed here. This place takes ' . config_games_plain_tag_list($m[1]) . '.';
        },
        '/^This element is not expected\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> is not a tag that can be used here.';
        },
        '/^Missing child element\(s\)\. Expected is (?:one of )?\( (.*) \)\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> is missing the required tag ' . config_games_plain_tag_list($m[1]) . '.';
        },
        '/^Character content other than whitespace is not allowed because the content type is \'element-only\'\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> contains text, but it can only contain tags.';
        },
        '/^Character content is not allowed, because the content type is empty\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> must be empty.';
        },
        '/^No matching global declaration available for the validation root\.$/' => function ($m) {
            return 'The XML must start with the <game_config> tag.';
        },
        '/^The attribute \'([^\']+)\' is not allowed\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> does not take an attribute called ' . $m[1] . '.';
        },
        '/^The attribute \'([^\']+)\' is required but missing\.$/' => function ($m) use ($tag) {
            return '<' . $tag . '> needs the attribute ' . $m[1] . '.';
        },
        '/^\[facet \'minLength\'\] .*minimum length of \'(\d+)\'\.$/' => function ($m) use ($what) {
            return $m[1] === '1' ? $what . ' cannot be empty.' : $what . ' must be at least ' . $m[1] . ' characters long.';
        },
        '/^\[facet \'maxLength\'\] .*maximum length of \'(\d+)\'\.$/' => function ($m) use ($what) {
            return $what . ' can be at most ' . $m[1] . ' characters long.';
        },
        '/^\[facet \'enumeration\'\] The value \'(.*)\' is not an element of the set \{(.*)\}\.$/s' => function ($m) use ($what) {
            return $what . ' must be one of: ' . str_replace("'", '', $m[2]) . " (it is '" . $m[1] . "').";
        },
        '/^\[facet \'pattern\'\] The value \'(.*)\' is not accepted by the pattern/s' => function ($m) use ($what) {
            return $what . " is not written in the expected form (it is '" . $m[1] . "').";
        },
        '/^\[facet \'minInclusive\'\] The value \'(.*)\' is less than the minimum value allowed \(\'(.*)\'\)\.$/' => function ($m) use ($what) {
            return $what . ' must be at least ' . $m[2] . " (it is '" . $m[1] . "').";
        },
        '/^\[facet \'maxInclusive\'\] The value \'(.*)\' is greater than the maximum value allowed \(\'(.*)\'\)\.$/' => function ($m) use ($what) {
            return $what . ' must be at most ' . $m[2] . " (it is '" . $m[1] . "').";
        },
        '/^\'(.*)\' is not a valid value of the atomic type \'xs:positiveInteger\'\.$/s' => function ($m) use ($what) {
            return $what . " must be a whole number greater than 0 (it is '" . $m[1] . "').";
        },
        '/^\'(.*)\' is not a valid value of the atomic type \'xs:(?:integer|int|nonNegativeInteger)\'\.$/s' => function ($m) use ($what) {
            return $what . " must be a whole number (it is '" . $m[1] . "').";
        },
        '/^\'(.*)\' is not a valid value of the atomic type \'xs:boolean\'\.$/s' => function ($m) use ($what) {
            return $what . " must be true or false (it is '" . $m[1] . "').";
        },
        // libxml repeats a facet failure as "not a valid value of type X" for schema-defined types: say it once.
        '/^\'.*\' is not a valid value of the atomic type \'[^:\']+\'\.$/s' => function ($m) {
            return null;
        },
    );
    foreach ($rules as $pattern => $say) {
        if (preg_match($pattern, $rest, $m)) {
            return $say($m);
        }
    }
    return $what . ' is not valid: ' . $rest;
}

/** The setting path and the tag path inside it, for a tag of the document. */
function config_games_problem_location(DOMElement $element): array
{
    $names = array();
    for ($node = $element; $node instanceof DOMElement; $node = $node->parentNode) {
        array_unshift($names, $node);
    }
    array_shift($names); // game_config itself
    $depth = 0;
    $path = array();
    if ($names && $names[0]->tagName === 'os') {
        $depth = min(count($names), 3);
    } elseif ($names) {
        $depth = 1;
    }
    foreach (array_slice($names, 0, $depth) as $node) {
        $path[] = $node->tagName;
    }
    $inside = array();
    foreach (array_slice($names, $depth) as $node) {
        $position = 1;
        for ($before = $node->previousSibling; $before; $before = $before->previousSibling) {
            if ($before instanceof DOMElement && $before->tagName === $node->tagName) {
                $position++;
            }
        }
        $inside[] = $node->tagName . '[' . $position . ']';
    }
    return array(implode('/', $path), implode('/', $inside));
}

/** The element a libxml error is about: the one named in the message that starts on the error's line. */
function config_games_problem_element(DOMDocument $dom, string $tag, int $line): ?DOMElement
{
    $found = null;
    foreach ($dom->getElementsByTagName('*') as $element) {
        if ($element->getLineNo() === $line && ($tag === '' || $element->tagName === $tag)) {
            return $element;
        }
        if ($tag !== '' && $element->tagName === $tag && $found === null && $element->getLineNo() <= $line) {
            $found = $element;
        }
    }
    return $found;
}

/**
 * A copy of the document with a line break in front of every tag, so an error line names exactly
 * one tag even when the XML was typed on a single line. Only the space between tags changes.
 */
function config_games_one_tag_per_line(DOMDocument $dom): DOMDocument
{
    $copy = new DOMDocument();
    $copy->preserveWhiteSpace = true;
    $copy->loadXML($dom->saveXML(), LIBXML_NONET);
    foreach (iterator_to_array($copy->getElementsByTagName('*')) as $element) {
        $before = $element->previousSibling;
        $broken = $before instanceof DOMText && strpos($before->nodeValue, "\n") !== false;
        if ($element->parentNode instanceof DOMElement && !$broken) {
            $element->parentNode->insertBefore($copy->createTextNode("\n"), $element);
        }
    }
    $lined = new DOMDocument();
    $lined->preserveWhiteSpace = true;
    $lined->loadXML($copy->saveXML(), LIBXML_NONET);
    return $lined;
}

/**
 * Validates a document against the schema. Returns a list of array(message, path, node, attr, line);
 * empty when the document is valid. A document edited in memory ($reload) is saved to a string and
 * read again so the line numbers of the errors match its tags; one just loaded from a file keeps
 * the line numbers of that file.
 */
function config_games_schema_problems(DOMDocument $dom, bool $reload = true): array
{
    $check = $dom;
    $previous = libxml_use_internal_errors(true);
    libxml_clear_errors();
    if ($reload) {
        $check = config_games_one_tag_per_line($dom);
    }
    $valid = $check->schemaValidate(XML_SCHEMA);
    $errors = libxml_get_errors();
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($valid === true) {
        return array();
    }
    $problems = array();
    foreach ($errors as $error) {
        $raw = trim($error->message);
        if (!preg_match("/^Element '([^']+)'(?:, attribute '([^']+)')?: (.*)\$/s", $raw, $m)) {
            $m = array($raw, '', '', $raw);
        }
        $message = config_games_plain_schema_message($m[1], $m[2], $m[3]);
        if ($message === null) {
            continue;
        }
        $element = config_games_problem_element($check, $m[1], (int)$error->line);
        $missing = ($element && strpos($m[3], 'Missing child element') === 0) ? config_games_missing_required($element) : array();
        if ($missing) {
            $message = '<' . $m[1] . '> is missing the required tag ' . implode(' and ', $missing) . '.';
        }
        list($path, $node) = $element ? config_games_problem_location($element) : array('', '');
        $problems[] = array('message' => $message, 'path' => $path, 'node' => $node, 'attr' => $m[2], 'line' => (int)$error->line);
    }
    if (!$problems) {
        $problems[] = array('message' => 'The XML does not follow the game configuration schema.', 'path' => '', 'node' => '', 'attr' => '', 'line' => 0);
    }
    return array_values(array_unique($problems, SORT_REGULAR));
}

/** Plain wording for a libxml "not well-formed" message. */
function config_games_plain_parse_message(string $message): string
{
    $message = trim($message);
    $rules = array(
        '/Opening and ending tag mismatch: (\S+) line (\d+) and (\S+)/' => function ($m) { return 'The tag <' . $m[1] . '> opened on line ' . $m[2] . ' is closed with </' . $m[3] . '>.'; },
        '/Premature end of data in tag (\S+) line (\d+)/' => function ($m) { return 'The tag <' . $m[1] . '> opened on line ' . $m[2] . ' is never closed.'; },
        '/EntityRef|xmlParseEntityRef|Entity \'.*\' not defined/' => function ($m) { return 'A & in the text must be written as &amp; (or put the text in a CDATA block).'; },
        '/StartTag: invalid element name|Unescaped \'<\' not allowed/' => function ($m) { return 'A < in the text must be written as &lt; (or put the text in a CDATA block).'; },
        '/AttValue|Specification mandates value for attribute/' => function ($m) { return 'An attribute value must be written in quotes, like key="value".'; },
        '/Extra content at the end of the document/' => function ($m) { return 'There is something after the closing tag of the XML.'; },
        '/Start tag expected/' => function ($m) { return 'The XML must start with a tag.'; },
        '/Document is empty/' => function ($m) { return 'The XML is empty.'; },
    );
    foreach ($rules as $pattern => $say) {
        if (preg_match($pattern, $message, $m)) {
            return $say($m);
        }
    }
    return 'The XML is not well-formed: ' . preg_replace('/\s+/', ' ', $message);
}

/** The well-formedness errors of the last load, in plain language, each with its line. */
function config_games_parse_errors(array $libxmlErrors): array
{
    $messages = array();
    foreach ($libxmlErrors as $error) {
        $messages[] = config_games_plain_parse_message($error->message) . ' (line ' . $error->line . ')';
    }
    return array_values(array_unique($messages)) ?: array('The XML is not well-formed.');
}

/**
 * The problems of the editor's posted settings as the page needs them: array(ok, errors) where each
 * error is array(path, node, attr, message). Nothing is written.
 */
function config_games_check_settings(string $path, array $text, array $xml): array
{
    list($dom, $errors) = config_games_edit_dom($path, $text, $xml);
    if ($dom === null) {
        return array(false, array_map('config_games_apply_error_problem', $errors));
    }
    $problems = config_games_schema_problems($dom);
    if (!$problems) {
        foreach (config_os_layout_problems($dom) as $message) {
            // "<post_install> is set for all OS and again for Linux" belongs to that OS's setting
            $path = preg_match('/\A<([a-z_]+)> is set for all OS and again for (Windows|Linux)/', $message, $m) ? 'os/' . strtolower($m[2]) . '/' . $m[1] : '';
            $problems[] = array('message' => $message, 'path' => $path, 'node' => '', 'attr' => '', 'line' => 0);
        }
        foreach (config_games_installation_errors($dom) as $message) {
            $problems[] = array('message' => $message, 'path' => config_games_installation_error_path($message), 'node' => '', 'attr' => '', 'line' => 0);
        }
    }
    return array(!$problems, $problems);
}

/** An error from config_games_edit_dom ("os/linux/cli_params: ...") as a problem pointing at its setting. */
function config_games_apply_error_problem(string $error): array
{
    $path = '';
    if (preg_match('#\A((?:os/(?:windows|linux)(?:/[A-Za-z_][A-Za-z0-9_-]*)?|[A-Za-z_][A-Za-z0-9_-]*)): (.*)\z#s', $error, $m)) {
        list(, $path, $error) = $m;
    }
    return array('message' => $error, 'path' => $path, 'node' => '', 'attr' => '', 'line' => 0);
}

/** "linux: rsync_source must ..." belongs to the rsync_source (or rsync_protect) setting of that platform. */
function config_games_installation_error_path(string $message): string
{
    if (!preg_match('/\A(?:(windows|linux): )?(.*)\z/s', $message, $m) || !preg_match('/rsync_(source|protect)/', $m[2], $tag)) {
        return '';
    }
    return ($m[1] === '' ? '' : 'os/' . $m[1] . '/') . 'rsync_' . $tag[1];
}

/** JSON answer for the page's live check. Settings or the whole raw XML are checked, never written. */
function config_games_ajax_validate(array $target, array $post): array
{
    if (isset($post['raw_xml_content'])) {
        $errors = array();
        foreach (config_games_raw_xml_errors((string)$post['raw_xml_content']) as $message) {
            $errors[] = array('message' => $message, 'path' => '', 'node' => '', 'attr' => '', 'line' => 0);
        }
        return array('ok' => !$errors, 'errors' => $errors, 'warnings' => array());
    }
    list($ok, $problems) = config_games_check_settings($target['path'], (array)($post['setting_text'] ?? array()), (array)($post['setting_xml'] ?? array()));
    return array('ok' => $ok, 'errors' => $problems, 'warnings' => array());
}
