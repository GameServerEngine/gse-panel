$(function() {
	var methodToRows = {
		download_zip: ['#scm-row-url', '#scm-row-path'],
		post_script: ['#scm-row-post-script'],
		config_edit: ['#scm-row-path', '#scm-row-config-edit-rule'],
		server_bot: ['#scm-row-url', '#scm-row-path', '.scm-row-server-bot'],
		rsync: ['#scm-row-rsync-folder', '#scm-row-post-script'],
		mod: ['#scm-row-mod-definition']
	};
	var allRows = [
		'#scm-row-mod-definition',
		'#scm-row-url',
		'#scm-row-rsync-folder',
		'#scm-row-path',
		'#scm-row-post-script',
		'#scm-row-config-edit-rule',
		'.scm-row-server-bot'
	];
	var $method = $('#scm-install-method');
	var $help = $('#scm-install-method-help');

	function syncRsyncFolder() {
		var $sel = $('#scm-rsync-folder-select');
		var $url = $('#scm-row-url input[name="url"]');
		if ($sel.length === 0) return;
		var v = $sel.val();
		if (v === '__other__' || (v === '' && $.trim($url.val()) !== '' && $sel.find('option[value="' + $url.val().replace(/\/?$/, '/') + '"]').length === 0)) {
			$sel.val('__other__');
			$('#scm-row-url').show();
		} else {
			$('#scm-row-url').hide();
			if (v !== '') { $url.val(v); }
		}
	}
	$(document).on('change', '#scm-rsync-folder-select', syncRsyncFolder);

	function applyContentTypeUi() {
		if ($method.length === 0) return;
		var value = $method.val();
		var shown = methodToRows[value] || [];
		for (var i = 0; i < allRows.length; i++) {
			$(allRows[i]).hide();
		}
		for (var j = 0; j < shown.length; j++) {
			$(shown[j]).show();
		}
		var selectedOption = $method.find('option:selected');
		var helpText = selectedOption.data('help') || '';
		$help.text(helpText);
		if (value === 'rsync') { syncRsyncFolder(); }
		$('#scm-path-label').text(value === 'config_edit' ? 'Config Target Path' : (value === 'server_bot' ? 'Download / Install Folder (optional)' : 'Target Path / Extract Path (optional)'));
	}

	// Mod definition: start from a ready one, or copy one OS part over the other (then change what differs).
	$('#scm-mod-library').on('change', function() {
		var v = $(this).val();
		if (v === '') return;
		var $def = $('#scm-mod-definition');
		if ($.trim($def.val()) === '' || window.confirm('Replace the definition in the box with this one?')) { $def.val(v); }
		$(this).val('');
	});
	function copyModPart(from, to) {
		var $def = $('#scm-mod-definition');
		var doc = new DOMParser().parseFromString($def.val(), 'application/xml');
		if (doc.getElementsByTagName('parsererror').length) { window.alert('The definition is not valid XML.'); return; }
		var mod = doc.documentElement, src = null, old = null;
		for (var n = mod.firstElementChild; n; n = n.nextElementSibling) {
			if (n.nodeName === from) src = n;
			if (n.nodeName === to) old = n;
		}
		if (!src) { window.alert('There is no <' + from + '> part to copy.'); return; }
		if (old && !window.confirm('Replace the <' + to + '> part?')) return;
		var copy = doc.createElement(to);
		for (var c = src.firstChild; c; c = c.nextSibling) { copy.appendChild(c.cloneNode(true)); }
		if (old) { mod.replaceChild(copy, old); } else { mod.appendChild(doc.createTextNode('\n  ')); mod.appendChild(copy); mod.appendChild(doc.createTextNode('\n')); }
		$def.val(new XMLSerializer().serializeToString(doc));
	}
	$('#scm-mod-copy-linux').on('click', function() { copyModPart('linux', 'windows'); });
	$('#scm-mod-copy-windows').on('click', function() { copyModPart('windows', 'linux'); });

	$method.on('change', applyContentTypeUi);
	applyContentTypeUi();

	var $userSelect = $('#scm-user-addon-select');
	var $userServerBotRows = $('.scm-user-server-bot-row');
	var $userBotArguments = $('#scm-user-bot-arguments');

	function updateUserServerBotUi() {
		if ($userSelect.length === 0) return;
		var $selected = $userSelect.find('option:selected');
		var isServerBot = String($selected.data('installMethod') || '') === 'server_bot';
		$userServerBotRows.toggle(isServerBot);
		if (isServerBot && !$userBotArguments.val()) {
			$userBotArguments.val(String($selected.data('botArguments') || ''));
		}
	}

	if ($userSelect.length) {
		$userSelect.on('change', function() {
			$userBotArguments.val(String($(this).find('option:selected').data('botArguments') || ''));
			updateUserServerBotUi();
		});
		updateUserServerBotUi();
	}
});
