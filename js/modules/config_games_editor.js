/*
 * Game/Mod Config editor: forms built from the schema, and checks while you type.
 *
 * The schema (types, child tags in order, attributes, limits) and the hints come from the page as JSON
 * (#cg-schema, produced by config_games_schema_json in modules/config_games/schema_model.php).
 *
 * 1. Every setting that holds tags (<cli_params>, <mods> ...) gets a form above its XML box: required
 *    tags and attributes are shown and marked, optional tags are listed under "Add a tag", repeating tags
 *    have "Add another". The form and the XML box stay in step; the XML box is what is saved.
 * 2. Every field is checked after you stop typing (300 ms): required, number, true/false, allowed values,
 *    pattern, length, unknown tags and well-formed XML. The same document is also sent to the server,
 *    which checks it against the schema and answers with errors for the tag they belong to.
 * 3. Save is held back while there are errors. Warnings do not hold it back.
 */
(function () {
    'use strict';
    var editor = document.getElementById('cg-editor');
    var schemaNode = document.getElementById('cg-schema');
    var form = document.getElementById('cg-form');
    if (!editor || !schemaNode || !form) { return; }
    var schema = JSON.parse(schemaNode.textContent);
    var types = schema.types;
    var DELAY = 300;

    // ---------- small helpers ----------

    function make(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined) { node.textContent = text; }
        return node;
    }

    function childElements(node) {
        return Array.prototype.filter.call(node.childNodes, function (n) { return n.nodeType === 1; });
    }

    function humanize(name) {
        return name.charAt(0).toUpperCase() + name.slice(1).replace(/_/g, ' ');
    }

    function findSpec(list, name) {
        for (var i = 0; i < (list || []).length; i++) {
            if (list[i].n === name) { return list[i]; }
        }
        return null;
    }

    function textTypeOf(type) {
        if (!type) { return null; }
        return type.k === 'simple' ? type : (type.x ? types[type.x] : null);
    }

    /** Hint of a tag ("parent>tag", then "tag") or of one of its attributes ("tag@attr", then "@attr"). */
    function hintFor(tag, parent, attr) {
        var hints = schema.hints;
        if (attr) { return hints[tag + '@' + attr] || hints['@' + attr] || null; }
        return hints[parent + '>' + tag] || hints[tag] || null;
    }

    // ---------- checking one value against a simple type ----------

    var NUMBER_BASES = { positiveInteger: 1, nonNegativeInteger: 1, integer: 1, int: 1, long: 1, short: 1, decimal: 1, double: 1, float: 1 };

    function isNumberType(type) {
        return !!(type && NUMBER_BASES[type.base]);
    }

    function checkValue(type, value) {
        if (!type || type.k !== 'simple') { return ''; }
        if (type.enum && type.enum.length) {
            return type.enum.indexOf(value) < 0 ? 'Must be one of: ' + type.enum.join(', ') + '.' : '';
        }
        if (type.minLength !== undefined && value.length < +type.minLength) {
            return +type.minLength === 1 ? 'Cannot be empty.' : 'Must be at least ' + type.minLength + ' characters.';
        }
        if (type.maxLength !== undefined && value.length > +type.maxLength) { return 'Can be at most ' + type.maxLength + ' characters.'; }
        if (type.length !== undefined && value.length !== +type.length) { return 'Must be exactly ' + type.length + ' characters.'; }
        if (type.pattern !== undefined) {
            try {
                if (!new RegExp('^(?:' + type.pattern + ')$').test(value)) { return 'Is not written in the expected form.'; }
            } catch (e) { /* a pattern the browser cannot read is left to the server */ }
        }
        var message = checkBase(type, value);
        return message || checkRange(type, value);
    }

    function checkBase(type, value) {
        var base = type.base;
        if (base === 'positiveInteger') {
            return /^\+?\d+$/.test(value) && parseInt(value, 10) > 0 ? '' : 'Must be a whole number greater than 0.';
        }
        if (base === 'nonNegativeInteger') { return /^\+?\d+$/.test(value) ? '' : 'Must be a whole number, 0 or more.'; }
        if (base === 'integer' || base === 'int' || base === 'long' || base === 'short') {
            return /^[+-]?\d+$/.test(value) ? '' : 'Must be a whole number.';
        }
        if (base === 'decimal' || base === 'double' || base === 'float') {
            return value.trim() !== '' && isFinite(Number(value)) ? '' : 'Must be a number.';
        }
        if (base === 'boolean') {
            return ['true', 'false', '0', '1'].indexOf(value) >= 0 ? '' : 'Must be true or false.';
        }
        return '';
    }

    function checkRange(type, value) {
        var n = Number(value);
        if (!isNumberType(type) || isNaN(n)) { return ''; }
        if (type.minInclusive !== undefined && n < +type.minInclusive) { return 'Must be at least ' + type.minInclusive + '.'; }
        if (type.maxInclusive !== undefined && n > +type.maxInclusive) { return 'Must be at most ' + type.maxInclusive + '.'; }
        if (type.minExclusive !== undefined && n <= +type.minExclusive) { return 'Must be more than ' + type.minExclusive + '.'; }
        if (type.maxExclusive !== undefined && n >= +type.maxExclusive) { return 'Must be less than ' + type.maxExclusive + '.'; }
        return '';
    }

    // ---------- checking a whole XML tree against the schema ----------

    function problem(node, attr, message) {
        return { node: node, attr: attr || '', message: message };
    }

    function checkAttributes(node, type, out) {
        var i;
        for (i = 0; i < node.attributes.length; i++) {
            var attr = node.attributes[i];
            if (attr.name.indexOf('xmlns') === 0) { continue; }
            var spec = findSpec(type.a, attr.name);
            if (!spec) {
                out.push(problem(node, attr.name, '<' + node.nodeName + '> does not take an attribute called ' + attr.name + '.'));
                continue;
            }
            var message = checkValue(types[spec.t], attr.value);
            if (message && !(attr.value === '' && !spec.req && !(types[spec.t] && types[spec.t].enum.length))) {
                out.push(problem(node, attr.name, message));
            }
        }
        (type.a || []).forEach(function (spec) {
            if (spec.req && !node.hasAttribute(spec.n)) { out.push(problem(node, spec.n, 'This attribute is required.')); }
        });
    }

    function checkChildren(node, type, out) {
        var counts = {};
        childElements(node).forEach(function (child) {
            var spec = findSpec(type.c, child.nodeName);
            if (!spec) {
                out.push(problem(child, '', '<' + child.nodeName + '> is not a tag that can be used inside <' + node.nodeName + '>.'));
                return;
            }
            counts[spec.n] = (counts[spec.n] || 0) + 1;
            if (spec.max !== null && counts[spec.n] > spec.max) {
                out.push(problem(child, '', '<' + child.nodeName + '> can only be used ' + spec.max + ' time(s) here.'));
            }
            checkNode(child, spec.t, out);
        });
        (type.c || []).forEach(function (spec) {
            if (spec.min > (counts[spec.n] || 0)) {
                out.push(problem(node, '', 'The required tag <' + spec.n + '> is missing.'));
            }
        });
    }

    function checkNode(node, typeName, out) {
        var type = types[typeName];
        if (!type) { return; }
        if (type.k === 'simple') {
            var simple = checkValue(type, node.textContent);
            if (simple) { out.push(problem(node, '', simple)); }
            return;
        }
        checkAttributes(node, type, out);
        checkChildren(node, type, out);
        if (childElements(node).length === 0 && type.x) {
            var message = checkValue(types[type.x], node.textContent);
            if (message) { out.push(problem(node, '', message)); }
        } else if (!type.x && /\S/.test(Array.prototype.map.call(node.childNodes, function (n) { return n.nodeType === 3 ? n.nodeValue : ''; }).join(''))) {
            out.push(problem(node, '', 'Contains text, but should only contain tags.'));
        }
    }

    function parseXml(text) {
        var doc = new DOMParser().parseFromString(text, 'application/xml');
        var broken = doc.getElementsByTagName('parsererror')[0];
        if (broken) {
            var line = /line(?: number)? (\d+)/i.exec(broken.textContent);
            return { error: 'This is not well-formed XML' + (line ? ' (around line ' + line[1] + ')' : '') + '. Check that every tag is closed and that & and < in text are written as &amp; and &lt;.' };
        }
        return { doc: doc };
    }

    // ---------- writing XML ----------

    function escapeText(text) {
        return text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
    }

    function escapeAttr(text) {
        return escapeText(text).replace(/"/g, '&quot;').replace(/\n/g, '&#10;');
    }

    function writeXml(node, depth) {
        var pad = new Array(depth + 1).join('  ');
        var out = pad + '<' + node.nodeName;
        Array.prototype.forEach.call(node.attributes, function (a) { out += ' ' + a.name + '="' + escapeAttr(a.value) + '"'; });
        var kids = childElements(node);
        if (!kids.length) {
            return node.textContent === '' ? out + '/>' : out + '>' + escapeText(node.textContent) + '</' + node.nodeName + '>';
        }
        return out + '>\n' + kids.map(function (k) { return writeXml(k, depth + 1) + '\n'; }).join('') + pad + '</' + node.nodeName + '>';
    }

    // ---------- building and ordering tags ----------

    /** A new tag with its required attributes and required child tags, all empty. */
    function newElement(doc, name, typeName) {
        var node = doc.createElement(name);
        var type = types[typeName];
        if (!type || type.k !== 'complex') { return node; }
        (type.a || []).forEach(function (a) { if (a.req) { node.setAttribute(a.n, ''); } });
        (type.c || []).forEach(function (spec) {
            for (var i = 0; i < spec.min; i++) { node.appendChild(newElement(doc, spec.n, spec.t)); }
        });
        return node;
    }

    /** Puts the child tags of a sequence or all type in the order the schema declares (same rule as the server). */
    function sortChildren(node, type) {
        if (type.o !== 'sequence' && type.o !== 'all') { return; }
        var rank = {};
        type.c.forEach(function (spec, i) { rank[spec.n] = i; });
        var last = 0;
        var keyed = childElements(node).map(function (child, position) {
            last = rank[child.nodeName] !== undefined ? rank[child.nodeName] : last;
            return { rank: last, position: position, node: child };
        });
        keyed.sort(function (a, b) { return a.rank - b.rank || a.position - b.position; });
        keyed.forEach(function (item) { node.appendChild(item.node); });
    }

    function addChild(node, type, spec) {
        var child = newElement(node.ownerDocument, spec.n, spec.t);
        var same = childElements(node).filter(function (c) { return c.nodeName === spec.n; });
        if (same.length) {
            same[same.length - 1].parentNode.insertBefore(child, same[same.length - 1].nextSibling);
        } else {
            node.appendChild(child);
        }
        sortChildren(node, type);
    }

    // ---------- the form of one setting ----------

    var templates = [];

    function templateFor(textarea) {
        return templates.filter(function (t) { return t.textarea === textarea; })[0] || null;
    }

    function Template(textarea, path, typeName) {
        this.textarea = textarea;
        this.typeName = typeName;
        this.tag = path.split('/').pop();
        this.host = make('div', 'cg-tpl');
        this.notes = new Map();      // XML node -> message element under its row
        this.fields = new Map();     // XML node -> its input
        this.attrs = new Map();      // XML node -> { attribute name: { note, field } }
        this.syncing = false;
        var caption = make('p', 'cg-muted', 'The same settings as XML. The form above and this box change each other.');
        textarea.parentNode.insertBefore(this.host, textarea);
        textarea.parentNode.insertBefore(caption, textarea);
        this.load();
    }

    Template.prototype.load = function () {
        var parsed = parseXml(this.textarea.value);
        this.doc = parsed.doc || null;
        this.root = this.doc ? this.doc.documentElement : null;
        if (this.root && this.root.nodeName !== this.tag) { this.root = null; }
        this.render();
    };

    /** The XML box follows the form. */
    Template.prototype.sync = function () {
        this.syncing = true;
        this.textarea.value = writeXml(this.root, 0);
        this.textarea.dispatchEvent(new Event('input', { bubbles: true }));
        this.syncing = false;
    };

    /** The tag at a position in the document order of the XML (the position a check found it at). */
    Template.prototype.nodeAt = function (index) {
        return this.root ? this.root.ownerDocument.getElementsByTagName('*')[index] || null : null;
    };

    /** The tag a server path like "cli_param[2]/name" points at, below the setting's own tag. */
    Template.prototype.resolve = function (path) {
        var node = this.root;
        (path ? path.split('/') : []).forEach(function (step) {
            var m = /^(.*)\[(\d+)\]$/.exec(step);
            var same = node ? childElements(node).filter(function (c) { return c.nodeName === m[1]; }) : [];
            node = same[+m[2] - 1] || null;
        });
        return node;
    };

    Template.prototype.render = function () {
        this.host.textContent = '';
        this.notes.clear();
        this.fields.clear();
        this.attrs.clear();
        if (!this.root) {
            this.host.appendChild(make('p', 'cg-muted', 'The form is not available while the XML below is broken. Fix the XML and it comes back.'));
            return;
        }
        var type = types[this.typeName];
        if (!childElements(this.root).length && !/\S/.test(this.root.textContent) && this.fillRequired(this.root, type)) {
            this.textarea.value = writeXml(this.root, 0);
        }
        this.notes.set(this.root, this.host.appendChild(make('p', 'cg-msg')));
        this.buildBody(this.root, type, this.host);
    };

    /** An empty tag starts with what the schema requires, so there is something to fill in. */
    Template.prototype.fillRequired = function (node, type) {
        var doc = this.doc;
        var added = false;
        (type.c || []).forEach(function (spec) {
            for (var i = 0; i < spec.min; i++) { node.appendChild(newElement(doc, spec.n, spec.t)); added = true; }
        });
        (type.a || []).forEach(function (a) {
            if (a.req && !node.hasAttribute(a.n)) { node.setAttribute(a.n, ''); added = true; }
        });
        return added;
    };

    Template.prototype.buildBody = function (node, type, host) {
        var self = this;
        (type.a || []).forEach(function (spec) { host.appendChild(self.attributeRow(node, spec)); });
        if (type.x && !childElements(node).length) {
            var textRow = make('div', 'cg-tpl__row');
            textRow.appendChild(self.valueInput(node, types[type.x], null, node.nodeName, ''));
            textRow.appendChild(make('p', 'cg-msg'));
            self.notes.set(node, textRow.lastChild);
            host.appendChild(textRow);
        }
        if (!type.c || !type.c.length) { return; }
        childElements(node).forEach(function (child) {
            var spec = findSpec(type.c, child.nodeName);
            host.appendChild(self.childRow(node, type, child, spec));
        });
        host.appendChild(self.addControls(node, type));
    };

    Template.prototype.headLine = function (name, parentName, required, onRemove, isAttr) {
        var hint = isAttr ? hintFor(parentName, null, name) : hintFor(name, parentName);
        var head = make('div', 'cg-card__head');
        head.appendChild(make('label', '', humanize(name)));
        head.appendChild(make('code', 'cg-card__tag', isAttr ? name : '<' + name + '>'));
        if (required) { head.appendChild(make('span', 'cg-badge', 'required')); }
        if (onRemove) {
            var remove = make('button', 'cg-card__remove', 'Remove');
            remove.type = 'button';
            remove.addEventListener('click', onRemove);
            head.appendChild(remove);
        }
        var box = make('div');
        box.appendChild(head);
        if (hint) {
            box.appendChild(make('p', 'cg-card__help', hint.help));
            if (hint.example) { box.appendChild(make('p', 'cg-card__example', 'Example: ' + hint.example)); }
        }
        return box;
    };

    Template.prototype.attributeRow = function (node, spec) {
        var row = make('div', 'cg-tpl__row');
        row.appendChild(this.headLine(spec.n, node.nodeName, spec.req, null, true));
        var field = row.appendChild(this.valueInput(node, types[spec.t], spec, node.nodeName, spec.n));
        var entry = this.attrs.get(node) || {};
        entry[spec.n] = { note: row.appendChild(make('p', 'cg-msg')), field: field };
        this.attrs.set(node, entry);
        return row;
    };

    Template.prototype.valueInput = function (node, type, attrSpec, tagName, attrName) {
        var self = this;
        var current = attrName ? node.getAttribute(attrName) || '' : node.textContent;
        var input;
        var asSelect = type && type.enum && type.enum.length;
        if (asSelect || (type && type.base === 'boolean')) {
            input = make('select');
            var values = asSelect ? type.enum.slice() : ['true', 'false'];
            if (attrSpec && !attrSpec.req) { values.unshift(''); }
            if (current !== '' && values.indexOf(current) < 0) { values.unshift(current); }
            if (!attrSpec && current === '' && values.indexOf('') < 0) { values.unshift(''); }
            values.forEach(function (v) {
                var option = make('option', '', v === '' ? '(not set)' : v);
                option.value = v;
                option.selected = v === current;
                input.appendChild(option);
            });
        } else if (type && isNumberType(type)) {
            input = make('input');
            input.type = 'number';
            input.step = type.base === 'decimal' || type.base === 'double' || type.base === 'float' ? 'any' : '1';
            if (type.base === 'positiveInteger') { input.min = '1'; }
            input.value = current;
        } else if (!attrName && /\n/.test(current)) {
            input = make('textarea');
            input.rows = 3;
            input.spellcheck = false;
            input.value = current;
        } else {
            input = make('input');
            input.type = 'text';
            input.spellcheck = false;
            input.value = current;
        }
        input.setAttribute('aria-label', humanize(attrName || tagName));
        input.addEventListener('input', function () { self.setValue(node, attrName, input.value); });
        input.addEventListener('change', function () { self.setValue(node, attrName, input.value); });
        if (!attrName) { this.fields.set(node, input); }
        return input;
    };

    Template.prototype.setValue = function (node, attrName, value) {
        if (attrName) {
            if (value === '' && !this.attributeRequired(node, attrName)) { node.removeAttribute(attrName); } else { node.setAttribute(attrName, value); }
        } else {
            node.textContent = value;
        }
        this.sync();
    };

    Template.prototype.attributeRequired = function (node, attrName) {
        var type = this.typeOfNode(node);
        var spec = type ? findSpec(type.a, attrName) : null;
        return !!(spec && spec.req);
    };

    /** The schema type of a tag in this setting's tree. */
    Template.prototype.typeOfNode = function (node) {
        var chain = [];
        for (var n = node; n && n !== this.root; n = n.parentNode) { chain.unshift(n.nodeName); }
        var typeName = this.typeName;
        for (var i = 0; i < chain.length; i++) {
            var spec = types[typeName] ? findSpec(types[typeName].c, chain[i]) : null;
            if (!spec) { return null; }
            typeName = spec.t;
        }
        return types[typeName] || null;
    };

    Template.prototype.childRow = function (parent, parentType, child, spec) {
        var self = this;
        var row = make('div', 'cg-tpl__row');
        var siblings = childElements(parent).filter(function (c) { return c.nodeName === child.nodeName; }).length;
        var canRemove = !spec || siblings > spec.min;
        var onRemove = canRemove ? function () { parent.removeChild(child); self.sync(); self.render(); schedule(); } : null;
        row.appendChild(this.headLine(child.nodeName, parent.nodeName, spec && spec.min > 0, onRemove, false));
        var childType = spec ? types[spec.t] : null;
        if (!spec) {
            this.notes.set(child, row.appendChild(make('p', 'cg-msg')));
            return row;
        }
        if (childType && childType.k === 'simple') {
            row.appendChild(this.valueInput(child, childType, null, child.nodeName, ''));
            this.notes.set(child, row.appendChild(make('p', 'cg-msg')));
            return row;
        }
        this.notes.set(child, row.appendChild(make('p', 'cg-msg')));
        this.buildBody(child, childType, row);
        return row;
    };

    Template.prototype.addControls = function (node, type) {
        var self = this;
        var present = {};
        childElements(node).forEach(function (c) { present[c.nodeName] = (present[c.nodeName] || 0) + 1; });
        var box = make('div', 'cg-add');
        var repeatable = type.c.filter(function (spec) { return present[spec.n] && (spec.max === null || present[spec.n] < spec.max); });
        repeatable.forEach(function (spec) {
            var another = make('button', 'xml-btn', 'Add another <' + spec.n + '>');
            another.type = 'button';
            another.addEventListener('click', function () { addChild(node, type, spec); self.sync(); self.render(); schedule(); });
            box.appendChild(another);
            box.appendChild(document.createTextNode(' '));
        });
        var absent = type.c.filter(function (spec) { return !present[spec.n]; });
        if (absent.length) {
            var select = make('select');
            select.setAttribute('aria-label', 'Add a tag to <' + node.nodeName + '>');
            var first = make('option', '', 'Add a tag (' + absent.length + ' available)');
            first.value = '';
            select.appendChild(first);
            absent.forEach(function (spec) {
                var option = make('option', '', humanize(spec.n) + ' <' + spec.n + '>' + (spec.min > 0 ? ' - required' : ''));
                option.value = spec.n;
                select.appendChild(option);
            });
            select.addEventListener('change', function () {
                var spec = findSpec(type.c, select.value);
                if (!spec) { return; }
                addChild(node, type, spec);
                self.sync();
                self.render();
                schedule();
            });
            box.appendChild(select);
        }
        if (!box.childNodes.length) { box.hidden = true; }
        return box;
    };

    // ---------- showing problems ----------

    /** Puts each problem under the row of its tag (or attribute) and turns the border red for errors. */
    Template.prototype.show = function (problems) {
        var spots = [];
        this.notes.forEach(function (note, node) { spots.push({ node: node, attr: '', note: note, field: null }); });
        this.attrs.forEach(function (entry, node) {
            Object.keys(entry).forEach(function (name) { spots.push({ node: node, attr: name, note: entry[name].note, field: entry[name].field }); });
        });
        spots.forEach(function (spot) { spot.note.textContent = ''; spot.note.className = 'cg-msg'; });
        this.fields.forEach(function (field) { field.classList.remove('cg-invalid'); });
        for (var i = 0; i < spots.length; i++) { if (spots[i].field) { spots[i].field.classList.remove('cg-invalid'); } }
        var self = this;
        problems.forEach(function (p) {
            var spot = spots.filter(function (s) { return s.node === p.node && s.attr === p.attr; })[0] ||
                spots.filter(function (s) { return s.node === p.node && s.attr === ''; })[0];
            if (!spot) { return; }
            spot.note.textContent += (spot.note.textContent ? ' ' : '') + p.message;
            spot.note.className = 'cg-msg cg-msg--' + p.level;
            var field = spot.field || self.fields.get(p.node);
            if (field && p.level === 'bad') { field.classList.add('cg-invalid'); }
        });
    };

    // ---------- the plain fields (one value per card) ----------

    function cardOf(field) { return field.closest('.cg-card'); }

    function noteOf(field) {
        var note = field.parentNode.querySelector(':scope > .cg-msg');
        if (!note) { note = field.parentNode.appendChild(make('p', 'cg-msg')); }
        return note;
    }

    function settingPath(field) {
        var m = /^setting_(?:text|xml)\[(.*)\]$/.exec(field.name || '');
        return m ? m[1] : '';
    }

    function typeNameForPath(path) {
        var parts = path.split('/');
        var owner = parts.length === 3 ? schema.platform : schema.root;
        var spec = findSpec(types[owner].c, parts[parts.length - 1]);
        return spec ? spec.t : null;
    }

    function tabOf(node) {
        var panel = node.closest('.cg-panel');
        return panel ? panel.id.replace('cg-tab-', '') : '';
    }

    function labelOf(field) {
        var card = cardOf(field);
        return card ? card.getAttribute('data-label') : 'Raw XML';
    }

    // ---------- one run of all checks ----------

    var results = { client: [], server: [], raw: [], rawServer: [] };
    var version = 0;            // goes up with every change
    var checkedVersion = -1;    // the version the server last answered for
    var waiting = [];           // callbacks waiting for an up-to-date server answer
    var timer = null;
    var running = false;

    function liveFields() {
        return Array.prototype.filter.call(form.querySelectorAll('[name^="setting_"]'), function (f) { return !f.disabled; });
    }

    function item(field, message, level, extra) {
        var entry = { field: field, label: labelOf(field), tab: tabOf(field), message: message, level: level };
        if (extra) { for (var k in extra) { entry[k] = extra[k]; } }
        return entry;
    }

    function checkTextField(field) {
        var path = settingPath(field);
        var typeName = typeNameForPath(path);
        var card = cardOf(field);
        var value = field.value;
        var out = [];
        if (typeName === null) { return [item(field, '<' + path.split('/').pop() + '> is not a tag the schema knows.', 'bad')]; }
        if (value === '') {
            if (card.classList.contains('cg-card--new')) {
                out.push(item(field, 'Empty: this setting is not saved until you fill it in.', 'warn'));
            } else if (card.getAttribute('data-required')) {
                out.push(item(field, 'This is required.', 'bad'));
            } else {
                var emptyMessage = checkValue(textTypeOf(types[typeName]), value);
                if (emptyMessage) { out.push(item(field, emptyMessage, 'bad')); }
            }
            return out;
        }
        var message = checkValue(textTypeOf(types[typeName]), value);
        if (message) { out.push(item(field, message, 'bad')); }
        if (!message && field.tagName !== 'TEXTAREA' && value !== value.trim()) { out.push(item(field, 'There are spaces at the start or end of this value.', 'warn')); }
        return out;
    }

    function checkXmlField(field) {
        var path = settingPath(field);
        var typeName = typeNameForPath(path);
        var tag = path.split('/').pop();
        var out = [];
        if (typeName === null) { return [item(field, '<' + tag + '> is not a tag the schema knows.', 'bad')]; }
        var parsed = parseXml(field.value);
        if (parsed.error) { return [item(field, parsed.error, 'bad')]; }
        if (parsed.doc.documentElement.nodeName !== tag) {
            return [item(field, 'The XML must start with <' + tag + '>.', 'bad')];
        }
        var found = [];
        checkNode(parsed.doc.documentElement, typeName, found);
        var all = Array.prototype.slice.call(parsed.doc.getElementsByTagName('*'));
        found.forEach(function (p) { out.push(item(field, p.message, 'bad', { xmlIndex: all.indexOf(p.node), attr: p.attr })); });
        return out;
    }

    function checkRawField(field) {
        var parsed = parseXml(field.value);
        if (parsed.error) { return [item(field, parsed.error, 'bad')]; }
        if (parsed.doc.documentElement.nodeName !== 'game_config') { return [item(field, 'The XML must start with <game_config>.', 'bad')]; }
        var found = [];
        checkNode(parsed.doc.documentElement, schema.root, found);
        return found.map(function (p) { return item(field, '<' + p.node.nodeName + '>: ' + p.message, 'bad'); });
    }

    function runClient() {
        var out = [];
        liveFields().forEach(function (field) {
            out = out.concat(field.name.indexOf('setting_xml[') === 0 ? checkXmlField(field) : checkTextField(field));
        });
        results.client = out;
        var raw = document.getElementById('cg-raw-xml');
        results.raw = raw ? checkRawField(raw) : [];
        draw();
    }

    // ---------- the server's answer ----------

    function formData(raw) {
        var data = new FormData();
        var source = raw ? raw.form : form;
        data.append('configuration_csrf', source.querySelector('[name="configuration_csrf"]').value);
        data.append('config_file', source.querySelector('[name="config_file"]').value);
        data.append('validate_ajax', '1');
        if (raw) {
            data.append('raw_xml_content', raw.value);
        } else {
            liveFields().forEach(function (f) { data.append(f.name, f.value); });
        }
        return data;
    }

    function askServer(raw, done) {
        fetch(form.getAttribute('action') + '&type=cleared&data_type=json', { method: 'POST', body: formData(raw), credentials: 'same-origin' })
            .then(function (response) { return response.json(); })
            .then(function (answer) { done(answer); })
            .catch(function () { done({ denied: 'The live check could not reach the server. The file is still checked when you save.' }); });
    }

    function serverItems(answer, rawMode) {
        var out = [];
        (answer.errors || []).forEach(function (e) {
            var field = null;
            if (!rawMode && e.path) { field = form.querySelector('[name="setting_text[' + e.path + ']"],[name="setting_xml[' + e.path + ']"]'); }
            if (rawMode) { field = document.getElementById('cg-raw-xml'); }
            var entry = { field: field, label: field ? labelOf(field) : 'File', tab: field ? tabOf(field) : '', message: e.message, level: 'bad', attr: e.attr };
            var template = field ? templateFor(field) : null;
            if (template && template.root) { entry.xml = template.resolve(e.node); }
            out.push(entry);
        });
        (answer.warnings || []).forEach(function (w) {
            out.push({ field: null, label: 'File', tab: '', message: w.message || w, level: 'warn' });
        });
        return out;
    }

    /** Asks the server about the form and the raw XML. Callbacks wait for an answer that is up to date. */
    function runServer(after) {
        if (after) { waiting.push(after); }
        if (running) { return; }
        running = true;
        var started = version;
        var raw = document.getElementById('cg-raw-xml');
        var pending = raw ? 2 : 1;
        var finish = function () {
            if (--pending > 0) { return; }
            running = false;
            checkedVersion = started;
            draw();
            if (version !== started) { runServer(); return; }
            var callbacks = waiting;
            waiting = [];
            callbacks.forEach(function (callback) { callback(); });
        };
        askServer(null, function (answer) {
            results.server = answer.denied ? [{ field: null, label: 'Live check', tab: '', message: answer.denied, level: 'warn' }] : serverItems(answer, false);
            finish();
        });
        if (raw) {
            askServer(raw, function (answer) {
                results.rawServer = answer.denied ? [] : serverItems(answer, true);
                finish();
            });
        }
    }

    // ---------- drawing ----------

    function allItems() {
        return results.client.concat(results.server, results.raw, results.rawServer);
    }

    /** One message per field: the browser's check comes first, so the server's answer only adds what the browser could not see. */
    function dedupe(items) {
        var seen = {};
        return items.filter(function (i) {
            var key = (i.field ? i.field.name || i.field.id : '') + '|' + i.level + '|' + (i.xml || i.xmlIndex !== undefined ? 'tag' : 'field') + '|' + i.message;
            var once = i.field && !i.xml && i.xmlIndex === undefined && i.level === 'bad' ? (i.field.name || i.field.id) + '|bad' : key;
            if (seen[once] || seen[key]) { return false; }
            seen[once] = seen[key] = true;
            return true;
        });
    }

    function drawField(field, items) {
        var mine = items.filter(function (i) { return i.field === field; });
        var inForm = templateFor(field) !== null;
        var shown = inForm ? mine.filter(function (i) { return !i.xml; }) : mine; // tag problems appear in the form above
        var errors = mine.filter(function (i) { return i.level === 'bad'; });
        var note = field.id === 'cg-raw-xml' ? rawNote(field) : noteOf(field);
        note.textContent = '';
        shown.slice(0, 5).forEach(function (i) { note.appendChild(make('span', '', i.message)); note.appendChild(make('br')); });
        if (shown.length > 5) { note.appendChild(make('span', '', 'and ' + (shown.length - 5) + ' more.')); }
        var bad = shown.some(function (i) { return i.level === 'bad'; });
        note.className = 'cg-msg' + (bad ? ' cg-msg--bad' : (shown.length ? ' cg-msg--warn' : ''));
        field.classList.toggle('cg-invalid', errors.length > 0 && (!inForm || bad));
    }

    function rawNote(field) {
        var note = field.parentNode.querySelector(':scope > .cg-msg');
        return note || field.parentNode.insertBefore(make('p', 'cg-msg'), field.nextSibling);
    }

    function drawTemplates(items) {
        templates.forEach(function (t) {
            var mine = [];
            items.forEach(function (i) {
                if (i.field !== t.textarea) { return; }
                var node = i.xml || (i.xmlIndex !== undefined ? t.nodeAt(i.xmlIndex) : null);
                if (!node) { return; }
                i.xml = node;
                var twin = mine.filter(function (m) { return m.node === node && m.attr === (i.attr || '') && m.level === i.level; });
                if (!twin.length) { mine.push({ node: node, attr: i.attr || '', message: i.message, level: i.level }); }
            });
            t.show(mine);
        });
    }

    function drawCounts(items) {
        var errors = items.filter(function (i) { return i.level === 'bad'; });
        var warnings = items.filter(function (i) { return i.level === 'warn'; });
        var status = document.getElementById('cg-status');
        status.className = 'cg-badge ' + (errors.length ? 'cg-badge--bad' : 'cg-badge--live');
        status.textContent = errors.length ? errors.length + ' validation problem(s)' : 'valid';
        var warn = document.getElementById('cg-warnings');
        warn.hidden = !warnings.length;
        warn.textContent = warnings.length + ' warning(s)';
        Array.prototype.forEach.call(editor.querySelectorAll('[data-tab-errors]'), function (badge) {
            var tab = badge.parentNode.getAttribute('data-tab');
            var count = errors.filter(function (i) { return i.tab === tab; }).length;
            badge.hidden = !count;
            badge.textContent = count + (count === 1 ? ' error' : ' errors');
        });
        drawList(errors);
    }

    function drawList(errors) {
        var box = document.getElementById('cg-errors');
        var list = box.querySelector('ul');
        list.textContent = '';
        errors.forEach(function (i) {
            var li = make('li');
            var link = make('a', '', i.label + ': ');
            link.href = '#';
            link.addEventListener('click', function (e) { e.preventDefault(); goTo(i); });
            li.appendChild(link);
            li.appendChild(document.createTextNode(i.message));
            list.appendChild(li);
        });
        box.hidden = !errors.length;
    }

    function goTo(entry) {
        if (entry.tab) {
            history.replaceState(null, '', '#cg-tab-' + entry.tab);
            window.dispatchEvent(new HashChangeEvent('hashchange'));
        }
        if (entry.field) { entry.field.scrollIntoView({ block: 'center' }); entry.field.focus(); }
    }

    function draw() {
        var items = dedupe(allItems());
        liveFields().concat([document.getElementById('cg-raw-xml')]).forEach(function (field) { if (field) { drawField(field, items); } });
        drawTemplates(items);
        drawCounts(items);
    }

    // ---------- when to run ----------

    function schedule() {
        version++;
        clearTimeout(timer);
        timer = setTimeout(function () { runClient(); runServer(); }, DELAY);
    }

    /** Errors that hold back saving the guided form, or the raw XML. */
    function blockingErrors(rawForm) {
        var items = rawForm ? results.raw.concat(results.rawServer) : results.client.concat(results.server);
        return items.filter(function (i) { return i.level === 'bad'; });
    }

    /** Save is held back while there are errors; the server is asked once more if its last answer is out of date. */
    function guardSave(event) {
        var button = event.submitter;
        var target = event.target;
        var rawForm = target !== form;
        if (!button || (button.name !== 'save_settings' && button.name !== 'save_xml')) { return; }
        clearTimeout(timer);
        runClient();
        var box = document.getElementById('cg-errors');
        if (blockingErrors(rawForm).length) {
            event.preventDefault();
            box.open = true;
            box.scrollIntoView({ block: 'center' });
            return;
        }
        if (checkedVersion !== version && typeof target.requestSubmit === 'function') {
            event.preventDefault();
            runServer(function () {
                if (blockingErrors(rawForm).length) { box.open = true; } else { target.requestSubmit(button); }
            });
        }
    }

    // ---------- start ----------

    Array.prototype.forEach.call(form.querySelectorAll('textarea[name^="setting_xml["]'), function (textarea) {
        var path = settingPath(textarea);
        var typeName = typeNameForPath(path);
        if (typeName && types[typeName] && types[typeName].k === 'complex' && types[typeName].c.length) {
            var template = new Template(textarea, path, typeName);
            templates.push(template);
            textarea.addEventListener('input', function () {
                if (template.syncing) { return; }
                template.load();
            });
        }
    });
    form.addEventListener('input', schedule);
    form.addEventListener('change', schedule);
    form.addEventListener('submit', guardSave);
    var rawBox = document.getElementById('cg-raw-xml');
    if (rawBox) {
        rawBox.addEventListener('input', schedule);
        rawBox.form.addEventListener('submit', guardSave);
    }
    Array.prototype.forEach.call(editor.querySelectorAll('[data-add-for]'), function (button) { button.addEventListener('click', schedule); });
    runClient();
    runServer();
}());
