(function () {
	if (window.__gseBell || document.getElementById('gse-bell')) return;
	window.__gseBell = true;
	if (/[?&]type=/.test(location.search) && /p=inbox/.test(location.search)) return;
	function esc(t) { var d = document.createElement('div'); d.textContent = t == null ? '' : String(t); return d.innerHTML; }
	var css = '#gse-bell{position:fixed;top:8px;right:14px;z-index:99999;font-family:Arial,sans-serif}' +
		'#gse-bell button{background:#1f2d3d;color:#fff;border:1px solid #3c4b5c;border-radius:20px;padding:6px 12px;font-size:16px;cursor:pointer;line-height:1}' +
		'#gse-bell .gb-count{background:#e74c3c;color:#fff;border-radius:10px;padding:1px 6px;font-size:12px;margin-left:6px;font-weight:bold}' +
		'#gse-bell .gb-panel{display:none;position:absolute;right:0;top:40px;width:340px;max-width:92vw;background:#fff;color:#222;border:1px solid #aaa;border-radius:6px;box-shadow:0 4px 16px rgba(0,0,0,.3)}' +
		'#gse-bell.open .gb-panel{display:block}' +
		'#gse-bell .gb-panel a{display:block;padding:9px 12px;border-bottom:1px solid #eee;color:#1a4f8b;text-decoration:none;font-size:14px}' +
		'#gse-bell .gb-panel a.unread{font-weight:bold;background:#f3f8ff}' +
		'#gse-bell .gb-panel small{display:block;color:#777;font-weight:normal;margin-top:2px}' +
		'#gse-bell .gb-panel .gb-all{text-align:center;font-weight:bold;border-bottom:0}' +
		'#gse-bell .gb-panel p{margin:0;padding:12px;font-size:14px}';
	var st = document.createElement('style'); st.textContent = css; document.head.appendChild(st);
	var box = document.createElement('div'); box.id = 'gse-bell';
	box.innerHTML = '<button type="button" title="Notifications" aria-label="Notifications">&#128276;<span class="gb-count" style="display:none"></span></button><div class="gb-panel"></div>';
	document.body.appendChild(box);
	var btn = box.querySelector('button'), panel = box.querySelector('.gb-panel'), cnt = box.querySelector('.gb-count');
	btn.addEventListener('click', function (e) { e.stopPropagation(); box.classList.toggle('open'); });
	document.addEventListener('click', function (e) { if (!box.contains(e.target)) box.classList.remove('open'); });
	function load() {
		fetch('home.php?m=notifications&p=inbox&type=bell', { credentials: 'same-origin' }).then(function (r) { return r.json(); }).then(function (d) {
			if (d.unread > 0) { cnt.style.display = ''; cnt.textContent = d.unread > 99 ? '99+' : d.unread; } else { cnt.style.display = 'none'; }
			var h = '';
			if (!d.items.length) h = '<p>No notifications.</p>';
			d.items.forEach(function (n) {
				h += '<a class="' + (n.unread ? 'unread' : '') + '" href="home.php?m=notifications&p=inbox&read_notification=' + n.id + '">' + esc(n.subject) + '<small>' + esc(n.time) + '</small></a>';
			});
			h += '<a class="gb-all" href="home.php?m=notifications&p=my_notifications">View all notifications (' + d.total + ')</a>';
			panel.innerHTML = h;
		}).catch(function () {});
	}
	load();
	setInterval(load, 120000);
})();
