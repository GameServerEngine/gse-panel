// The notification bell at the top right of every panel page: an icon with the unread count.
// Clicking it opens the newest notifications; each one opens on the Notifications page.
(function () {
	if (window.__gseBell || document.getElementById('gse-bell') || window.self !== window.top) return;
	window.__gseBell = true;
	var PAGE = 'home.php?m=notifications&p=my_notifications';
	var LEVEL = { red: '#e74c3c', yellow: '#d4a017', blue: '#3498db' };
	function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
	var css =
		'#gse-bell{position:absolute;top:18px;right:24px;z-index:1000;font-family:inherit}' +
		'#gse-bell .gb-btn{position:relative;display:block;background:none;border:0;padding:6px;cursor:pointer;color:#dfe6ee;line-height:0;border-radius:6px}' +
		'#gse-bell .gb-btn:hover,#gse-bell.open .gb-btn{color:#fff;background:rgba(255,255,255,.08)}' +
		'#gse-bell .gb-btn svg{width:24px;height:24px}' +
		'#gse-bell .gb-count{position:absolute;top:0;right:0;min-width:18px;height:18px;padding:0 5px;border-radius:9px;background:#e74c3c;color:#fff;' +
			'font-size:11px;font-weight:bold;line-height:18px;text-align:center;box-shadow:0 0 0 2px #0b141d}' +
		'#gse-bell .gb-panel{display:none;position:absolute;right:0;top:44px;width:360px;max-width:92vw;background:#101b26;color:#dfe6ee;' +
			'border:1px solid #2b3d4f;border-radius:6px;box-shadow:0 8px 24px rgba(0,0,0,.55);overflow:hidden}' +
		'#gse-bell.open .gb-panel{display:block}' +
		'#gse-bell .gb-head{padding:10px 14px;border-bottom:1px solid #2b3d4f;font-weight:bold;text-transform:uppercase;letter-spacing:.5px;font-size:13px}' +
		'#gse-bell .gb-item{display:block;padding:9px 14px 9px 11px;border-left:3px solid transparent;border-bottom:1px solid #1d2b39;color:#9fc5ec;text-decoration:none;font-size:14px}' +
		'#gse-bell .gb-item:hover{background:#16273a;color:#cfe3f7;text-decoration:none}' +
		'#gse-bell .gb-item.unread{color:#fff;font-weight:bold;background:#132233}' +
		'#gse-bell .gb-item small{display:block;color:#7f8fa0;font-weight:normal;margin-top:2px}' +
		'#gse-bell .gb-all{display:block;padding:10px;text-align:center;color:#6fb3ff;font-size:13px;text-decoration:none}' +
		'#gse-bell .gb-all:hover{background:#16273a;text-decoration:none}' +
		'#gse-bell .gb-empty{margin:0;padding:14px;font-size:14px;color:#9aa8b6}';
	var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
	var box = document.createElement('div'); box.id = 'gse-bell';
	box.innerHTML = '<button type="button" class="gb-btn" title="Notifications" aria-label="Notifications" aria-haspopup="true">' +
		'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
		'<path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/></svg>' +
		'<span class="gb-count" style="display:none"></span></button><div class="gb-panel" role="menu"></div>';
	document.body.appendChild(box);
	var btn = box.querySelector('.gb-btn'), panel = box.querySelector('.gb-panel'), cnt = box.querySelector('.gb-count');
	btn.addEventListener('click', function (e) { e.stopPropagation(); box.classList.toggle('open'); if (box.classList.contains('open')) load(); });
	document.addEventListener('click', function (e) { if (!box.contains(e.target)) box.classList.remove('open'); });
	document.addEventListener('keydown', function (e) { if (e.key === 'Escape') box.classList.remove('open'); });
	function load() {
		fetch(PAGE + '&bell=1&type=cleared&data_type=json', { credentials: 'same-origin' })
			.then(function (r) { return r.json(); })
			.then(function (d) {
				if (d.unread > 0) { cnt.style.display = ''; cnt.textContent = d.unread > 99 ? '99+' : d.unread; } else { cnt.style.display = 'none'; }
				btn.title = d.unread > 0 ? d.unread + ' unread notification' + (d.unread === 1 ? '' : 's') : 'Notifications';
				var h = '<div class="gb-head">Notifications</div>';
				if (!d.items.length) h += '<p class="gb-empty">You have no notifications.</p>';
				d.items.forEach(function (n) {
					h += '<a class="gb-item' + (n.unread ? ' unread' : '') + '" style="border-left-color:' + (n.unread ? (LEVEL[n.level] || LEVEL.blue) : 'transparent') + '"' +
						' href="' + PAGE + '&read=' + n.id + '">' + esc(n.subject) + '<small>' + esc(n.time) + '</small></a>';
				});
				h += '<a class="gb-all" href="' + PAGE + '">View all notifications (' + d.total + ')</a>';
				panel.innerHTML = h;
			})
			.catch(function () {});
	}
	load();
	setInterval(load, 120000);
})();
