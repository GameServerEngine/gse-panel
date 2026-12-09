/*
 * The chat box script (assistant_ui.php puts this file inside a <script> tag after it has set window.assistantChatConfig).
 * Everything the model or the log gives us is put on the page with textContent, never as HTML.
 *
 * Flow of one question: ask.php answers at once (stage 1). If it says `deep`, deep.php starts a background
 * job (stage 2) and this script polls job.php until the answer is ready. Administrators go on by themselves;
 * for everybody else the quick answer carries an "Investigate deeper" button.
 */
(function () {
	var cfg = window.assistantChatConfig;
	var log = document.getElementById('assistant-log');
	var form = document.getElementById('assistant-form');
	var input = document.getElementById('assistant-input');
	var send = document.getElementById('assistant-send');
	var working = null;
	var busy = false;
	var historyBox = null;
	var oldestId = 0;

	// ---- small helpers --------------------------------------------------------------------------

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) { node.className = className; }
		if (text !== undefined) { node.textContent = text; }
		return node;
	}

	function scrollDown() { log.scrollTop = log.scrollHeight; }

	function post(url, fields) {
		var data = new URLSearchParams();
		Object.keys(fields).forEach(function (k) { data.set(k, fields[k]); });
		data.set('csrf', cfg.csrf);
		data.set('scope', cfg.scope);
		return fetch(url, { method: 'POST', body: data, credentials: 'same-origin' }).then(function (r) { return r.json(); });
	}

	// A real, visible button. variant: '' (plain), 'assistant-primary' or 'assistant-danger'. 'monitorbutton' stays for the themes.
	function makeButton(label, variant, onClick) {
		var button = el('button', 'monitorbutton assistant-btn ' + variant, label);
		button.type = 'button';
		button.addEventListener('click', function () { onClick(button); });
		return button;
	}

	function makeLink(label, href, variant) {
		var link = el('a', 'monitorbutton assistant-btn ' + variant, label);
		link.href = href;
		return link;
	}

	function copyText(text, button) {
		function done() {
			button.textContent = 'Copied';
			setTimeout(function () { button.textContent = 'Copy'; }, 1500);
		}
		function fallback() {
			var area = document.createElement('textarea');
			area.value = text;
			area.style.cssText = 'position:fixed;left:-9999px';
			document.body.appendChild(area);
			area.select();
			try { document.execCommand('copy'); done(); } catch (e) { /* nothing more to try */ }
			document.body.removeChild(area);
		}
		if (navigator.clipboard && navigator.clipboard.writeText) {
			navigator.clipboard.writeText(text).then(done, fallback);
		} else {
			fallback();
		}
	}

	// ---- turning text into readable blocks ---------------------------------------------------------

	// `code` and **bold** inside one line.
	function addInline(parent, text) {
		text.split(/(`[^`\n]+`|\*\*[^*\n]+\*\*)/).forEach(function (part) {
			if (part === '') { return; }
			if (part.length > 2 && part.charAt(0) === '`' && part.slice(-1) === '`') {
				parent.appendChild(el('code', '', part.slice(1, -1)));
			} else if (part.length > 4 && part.slice(0, 2) === '**' && part.slice(-2) === '**') {
				parent.appendChild(el('strong', '', part.slice(2, -2)));
			} else {
				parent.appendChild(document.createTextNode(part));
			}
		});
	}

	function codeBlock(language, code) {
		var box = el('div', 'assistant-code');
		var bar = el('div', 'assistant-code-bar');
		bar.appendChild(el('span', '', language || 'code'));
		bar.appendChild(makeButton('Copy', 'assistant-small', function (button) { copyText(code, button); }));
		box.appendChild(bar);
		var pre = el('pre');
		pre.appendChild(el('code', '', code));
		box.appendChild(pre);
		return box;
	}

	// Paragraphs, # headings, bullet and numbered lists, ``` code blocks.
	function renderText(box, text) {
		var lines = String(text || '').replace(/\r/g, '').split('\n');
		var paragraph = null;
		var list = null;
		var listType = '';
		var i = 0;
		while (i < lines.length) {
			var line = lines[i].replace(/\s+$/, '');
			var fence = line.match(/^\s*```\s*([A-Za-z0-9_+-]*)\s*$/);
			if (fence) {
				var code = [];
				i++;
				while (i < lines.length && !/^\s*```\s*$/.test(lines[i])) { code.push(lines[i]); i++; }
				box.appendChild(codeBlock(fence[1], code.join('\n')));
				paragraph = null;
				list = null;
				i++;
				continue;
			}
			var heading = line.match(/^\s{0,3}(#{1,3})\s+(.*)$/);
			var item = line.match(/^\s*([-*•]|\d+[.)])\s+(.*)$/);
			if (heading) {
				var h = el(heading[1].length === 3 ? 'h4' : 'h3');
				addInline(h, heading[2]);
				box.appendChild(h);
				paragraph = null;
				list = null;
			} else if (item) {
				var type = /\d/.test(item[1]) ? 'ol' : 'ul';
				if (!list || listType !== type) {
					list = el(type);
					listType = type;
					box.appendChild(list);
				}
				var li = el('li');
				addInline(li, item[2]);
				list.appendChild(li);
				paragraph = null;
			} else if (line.trim() === '') {
				paragraph = null;
				list = null;
			} else {
				list = null;
				if (!paragraph) {
					paragraph = el('p');
					box.appendChild(paragraph);
				} else {
					paragraph.appendChild(document.createElement('br'));
				}
				addInline(paragraph, line);
			}
			i++;
		}
	}

	// ---- messages ----------------------------------------------------------------------------------

	// kind: 'me', 'ai' or 'panel'. Returns array(box, body) so buttons can be added under it.
	function buildMessage(kind, who, text, tag, old) {
		var box = el('div', 'assistant-msg assistant-' + kind + (old ? ' assistant-old' : ''));
		var name = el('div', 'assistant-who', who);
		if (tag) { name.appendChild(el('span', 'assistant-tag', tag)); }
		box.appendChild(name);
		var body = el('div', 'assistant-body');
		renderText(body, text);
		box.appendChild(body);
		return { box: box, body: body, actions: null };
	}

	function appendToLog(node) {
		if (working && working.parentNode === log) {
			log.insertBefore(node, working);
		} else {
			log.appendChild(node);
		}
	}

	function addMessage(kind, who, text, tag) {
		var msg = buildMessage(kind, who, text, tag, false);
		appendToLog(msg.box);
		scrollDown();
		return msg;
	}

	// The row of buttons under a message (made when the first button is added).
	function actionsOf(msg) {
		if (!msg.actions) {
			msg.actions = el('div', 'assistant-actions');
			msg.box.appendChild(msg.actions);
		}
		return msg.actions;
	}

	// ---- "Dave is working..." ------------------------------------------------------------------------

	function showWorking(progress) {
		if (!working) {
			working = el('div', 'assistant-working');
			var title = el('div', 'assistant-working-title', cfg.aiName + ' is working');
			var dots = el('span', 'assistant-dots');
			dots.appendChild(el('span'));
			dots.appendChild(el('span'));
			dots.appendChild(el('span'));
			title.appendChild(dots);
			working.appendChild(title);
			working.appendChild(el('div', 'assistant-progress'));
			log.appendChild(working);
		}
		working.lastChild.textContent = progress || '';
		scrollDown();
	}

	function hideWorking() {
		if (working && working.parentNode) { working.parentNode.removeChild(working); }
		working = null;
	}

	function setBusy(value) {
		busy = value;
		send.disabled = value;
	}

	// ---- buttons the assistant offers ---------------------------------------------------------------

	function panelSays(text) { return addMessage('panel', 'Panel', text); }

	function showNewPassword(msg, password) {
		var line = el('div', 'assistant-body');
		line.appendChild(document.createTextNode('New password: '));
		var code = el('code', '', password);
		code.style.userSelect = 'all';
		line.appendChild(code);
		line.appendChild(el('p', '', 'Copy it now. This message goes away when you leave the page.'));
		msg.box.appendChild(line);
	}

	function resetButton(button) {
		return makeButton(button.label, 'assistant-danger', function (el0) {
			if (!window.confirm(button.label + '?\nThe old password stops working straight away.')) { return; }
			el0.disabled = true;
			post('modules/assistant/confirm.php', { what: button.what, db_id: button.db_id || 0, home_id: button.home_id || 0 })
				.then(function (reply) {
					var msg = panelSays(reply.message || '');
					if (reply.ok && reply.password) { showNewPassword(msg, reply.password); }
				})
				.catch(function () { panelSays('Something went wrong. Nothing was changed.'); });
		});
	}

	// A file change the assistant proposed: show the exact difference, then Apply / Discard (and Undo afterwards).
	function proposalBox(button, actions) {
		post('modules/assistant/confirm.php', { what: 'proposal_view', id: button.id }).then(function (view) {
			var box = el('div', 'assistant-proposal');
			if (!view.ok) {
				box.textContent = view.message || 'That change was not found.';
				actions.appendChild(box);
				return;
			}
			box.appendChild(el('b', '', (view.is_new ? 'New file: ' : 'Change to: ') + view.target + (view.status !== 'pending' ? ' (' + view.status + ')' : '')));
			if (view.note) { box.appendChild(el('div', '', view.note)); }
			box.appendChild(el('pre', '', view.diff || '(no difference)'));
			var say = function (reply) { panelSays(reply.message || ''); return reply; };
			if (view.status === 'pending') {
				var row = el('div', 'assistant-actions');
				row.appendChild(makeButton('Apply this change', 'assistant-primary', function (apply) {
					apply.disabled = true;
					post('modules/assistant/confirm.php', { what: 'proposal_apply', id: button.id }).then(say).then(function (reply) {
						if (reply.ok && reply.undo) {
							row.appendChild(makeButton('Undo that change', 'assistant-danger', function (undo) {
								undo.disabled = true;
								post('modules/assistant/confirm.php', { what: 'proposal_undo', id: button.id }).then(say);
							}));
						}
					}).catch(function () { panelSays('Something went wrong. Nothing was changed.'); });
				}));
				row.appendChild(makeButton('Discard', 'assistant-danger', function (discard) {
					discard.disabled = true;
					post('modules/assistant/confirm.php', { what: 'proposal_discard', id: button.id }).then(say);
				}));
				box.appendChild(row);
			}
			actions.appendChild(box);
			scrollDown();
		}).catch(function () { panelSays('Something went wrong.'); });
	}

	// start is the only plain "go" link; stop and restart interrupt players, so they are red.
	function serverLinkVariant(url) {
		return /[?&]p=(restart|stop)(&|$)/.test(url) ? 'assistant-danger' : 'assistant-primary';
	}

	function addButtons(msg, buttons) {
		if (!buttons.length) { return; }
		var actions = actionsOf(msg);
		buttons.forEach(function (button) {
			if (button.type === 'reset') {
				actions.appendChild(resetButton(button));
			} else if (button.type === 'proposal') {
				proposalBox(button, actions);
			} else if (button.type === 'undo') {
				actions.appendChild(makeButton(button.label, 'assistant-danger', function (undo) {
					undo.disabled = true;
					post('modules/assistant/confirm.php', { what: 'proposal_undo', id: button.id }).then(function (reply) { panelSays(reply.message || ''); });
				}));
			} else if (button.type === 'patch') {
				// Administrators only: the file is checked again on the server.
				actions.appendChild(makeLink(button.label, 'modules/assistant/patch.php?id=' + encodeURIComponent(button.id), 'assistant-primary'));
			} else if (button.url && button.url.indexOf('home.php?m=gamemanager&p=') === 0) {
				// Only links to the panel's own server pages are shown.
				actions.appendChild(makeLink(button.label, button.url, serverLinkVariant(button.url)));
			}
		});
		scrollDown();
	}

	// ---- asking: quick answer, then the deeper check ------------------------------------------------

	function wait(ms) { return new Promise(function (resolve) { setTimeout(resolve, ms); }); }

	// Polls job.php every 2 seconds until the check is finished. Gives up after about 22 minutes.
	function poll(job, round, failures) {
		if (round > 660) {
			return Promise.resolve({ status: 'error', text: 'The deeper check is taking too long. Please try again.' });
		}
		return wait(2000).then(function () {
			return post('modules/assistant/job.php', { job: job });
		}).then(function (reply) {
			if (reply.status === 'done' || reply.status === 'error') { return reply; }
			if (reply.status) { showWorking(reply.progress || 'Working on it...'); }
			return poll(job, round + 1, 0);
		}).catch(function () {
			return failures >= 3 ? { status: 'error', text: 'Lost contact with the panel. Please try again.' } : poll(job, round + 1, failures + 1);
		});
	}

	// The admin chat's radio groups. Customers have none: readChoice() is empty and the server uses Smart + Average.
	// The server checks every value again; a value outside its list, or from a non-admin, is ignored there.
	function readChoice() {
		var choice = {};
		['brain', 'effort'].forEach(function (name) {
			var picked = document.querySelector('input[name="assistant-' + name + '"]:checked');
			if (picked) { choice[name] = picked.value; }
		});
		return choice;
	}

	function resetChoice() {
		var defaults = { brain: 'smart', effort: 'average' };
		Object.keys(defaults).forEach(function (name) {
			var radio = document.querySelector('input[name="assistant-' + name + '"][value="' + defaults[name] + '"]');
			if (radio) { radio.checked = true; }
		});
	}

	function withChoice(data, choice) {
		if (choice && choice.brain) { data.brain = choice.brain; }
		if (choice && choice.effort) { data.effort = choice.effort; }
		return data;
	}

	// Stage 2. Returns a promise that ends when the answer is on the page.
	function startDeep(question, choice) {
		setBusy(true);
		showWorking('Starting the deeper check...');
		return post('modules/assistant/deep.php', withChoice({ question: question }, choice)).then(function (reply) {
			if (!reply.job) { return { status: 'error', text: reply.text || 'The deeper check could not be started.' }; }
			return poll(reply.job, 0, 0);
		}).catch(function () {
			return { status: 'error', text: 'Something went wrong. Please try again.' };
		}).then(function (reply) {
			hideWorking();
			var msg = addMessage('ai', cfg.aiName, reply.text || '', 'deeper check');
			addButtons(msg, reply.buttons || []);
			setBusy(false);
		});
	}

	// Customers decide whether the deeper check is worth the wait.
	function offerDeep(question, msg) {
		actionsOf(msg).appendChild(makeButton('Investigate deeper', 'assistant-primary', function (button) {
			button.disabled = true;
			startDeep(question).then(function () { input.focus(); });
		}));
		scrollDown();
	}

	function ask(question) {
		question = question.trim();
		if (question === '' || busy) { return; }
		addMessage('me', 'You', question);
		input.value = '';
		autoGrow();
		setBusy(true);
		showWorking('Reading your question...');
		// Brain and Effort (admin chat) count for this one question only; they go back to Smart + Average as it is sent.
		var choice = readChoice();
		resetChoice();
		post('modules/assistant/ask.php', withChoice({ question: question }, choice)).then(function (reply) {
			hideWorking();
			var msg = reply.text ? addMessage('ai', cfg.aiName, reply.text) : null;
			if (msg) { addButtons(msg, reply.buttons || []); }
			if (reply.deep && reply.auto_deep) {
				return startDeep(question, choice);
			}
			if (reply.deep) { offerDeep(question, msg); }
			setBusy(false);
		}).catch(function () {
			hideWorking();
			addMessage('ai', cfg.aiName, 'Something went wrong. Please try again.');
			setBusy(false);
		}).then(function () { input.focus(); });
	}

	// ---- the person's earlier conversations (display only) -------------------------------------------

	function oldItems(items) {
		var fragment = document.createDocumentFragment();
		items.forEach(function (item) {
			if (!item.deeper) {
				fragment.appendChild(buildMessage('me', 'You', item.question, '', true).box);
			}
			fragment.appendChild(buildMessage('ai', cfg.aiName, item.answer, item.deeper ? 'deeper check' : '', true).box);
		});
		return fragment;
	}

	function loadHistory(before) {
		var fields = before ? { before: before } : {};
		return post('modules/assistant/history.php', fields).then(function (reply) {
			if (!reply.items) { return; }
			var itemsBox = historyBox.itemsBox;
			var heightBefore = log.scrollHeight;
			itemsBox.insertBefore(oldItems(reply.items), itemsBox.firstChild);
			if (reply.items.length) {
				oldestId = reply.items[0].id;
				historyBox.divider.style.display = '';
			}
			historyBox.older.style.display = reply.more ? '' : 'none';
			if (before) { log.scrollTop += log.scrollHeight - heightBefore; } else { scrollDown(); }
		}).catch(function () { /* no history is not a reason to stop the chat */ });
	}

	function setUpHistory() {
		var box = el('div', 'assistant-history');
		var older = el('div', 'assistant-older');
		older.style.display = 'none';
		older.appendChild(makeButton('Show older', '', function (button) {
			button.disabled = true;
			loadHistory(oldestId).then(function () { button.disabled = false; });
		}));
		var itemsBox = el('div');
		var divider = el('div', 'assistant-divider', 'Earlier conversations above');
		divider.style.display = 'none';
		box.appendChild(older);
		box.appendChild(itemsBox);
		box.appendChild(divider);
		log.appendChild(box);
		historyBox = { older: older, itemsBox: itemsBox, divider: divider };
	}

	// ---- the question box ----------------------------------------------------------------------------

	// Two lines to start with, grows with the text up to about 8 lines, then scrolls.
	function autoGrow() {
		var style = window.getComputedStyle(input);
		var line = parseFloat(style.lineHeight) || 20;
		var frame = input.offsetHeight - input.clientHeight;
		var most = line * 8 + parseFloat(style.paddingTop) + parseFloat(style.paddingBottom) + frame;
		input.style.height = 'auto';
		var wanted = input.scrollHeight + frame;
		input.style.height = Math.min(wanted, most) + 'px';
		input.style.overflowY = wanted > most ? 'auto' : 'hidden';
	}

	input.addEventListener('input', autoGrow);
	input.addEventListener('keydown', function (event) {
		if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
			event.preventDefault();
			ask(input.value);
		}
	});
	form.addEventListener('submit', function (event) {
		event.preventDefault();
		ask(input.value);
	});

	setUpHistory();
	loadHistory(0).then(function () {
		if (cfg.askNow === '') { return; }
		// Ask once: a reload of the page must not ask the same question again.
		if (window.history && window.history.replaceState) {
			window.history.replaceState(null, '', window.location.href.replace(/([?&])q=[^&]*(&|$)/, '$1').replace(/[?&]$/, ''));
		}
		ask(cfg.askNow);
	});
})();
