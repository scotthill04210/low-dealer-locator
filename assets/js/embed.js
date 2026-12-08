(function () {
	var css = '.low-dl-embed{width:100%;position:relative;transition:height .15s ease}.low-dl-embed iframe{display:block;width:100%;height:100%;border:0}';
	var frames = [];
	var IFRAME_SRC = '';
	var IFRAME_TITLE = 'Dealer locator';

	function scriptSrc() {
		var el = document.currentScript;
		if (!el) {
			el = document.querySelector('script[src*="embed.js"]');
		}
		return el ? el.src : '';
	}

	function resolveSrc() {
		var src;
		var href;
		if (IFRAME_SRC) {
			return IFRAME_SRC;
		}
		src = scriptSrc();
		if (!src) {
			return '';
		}
		try {
			href = new URL(src, document.baseURI || location.href);
			return href.origin + '/?low_dl_embed=1';
		} catch (err) {
			return '';
		}
	}

	function resolveTitle() {
		if (IFRAME_TITLE) {
			return IFRAME_TITLE;
		}
		return 'Dealer locator';
	}

	function originOf(src) {
		try {
			return new URL(src, location.href).origin;
		} catch (err) {
			return '';
		}
	}

	function estimate(wrap) {
		var parent = wrap.parentNode;
		var w = wrap.clientWidth;
		if (!w) {
			w = parent ? parent.clientWidth : 0;
		}
		if (!w) {
			w = window.innerWidth;
		}
		if (!(w >= 783)) {
			return 900;
		}
		return Math.round(Math.min(720, Math.max(560, w * 0.5)));
	}

	function applyEstimate(wrap) {
		if (wrap.getAttribute('data-measured') === '1') {
			return;
		}
		wrap.style.minHeight = '0px';
		wrap.style.height = estimate(wrap) + 'px';
	}

	function watch(wrap) {
		var lastW = wrap.clientWidth;
		function onWidth() {
			var w;
			if (wrap.getAttribute('data-measured') === '1') {
				return;
			}
			w = wrap.clientWidth;
			if (w === lastW) {
				return;
			}
			lastW = w;
			applyEstimate(wrap);
		}
		if (window.ResizeObserver) {
			new window.ResizeObserver(onWidth).observe(wrap);
			return;
		}
		window.addEventListener('resize', onWidth);
	}

	function onMessage(ev) {
		var d = ev.data;
		var h;
		var i = 0;
		var frame;
		var wrap;
		if (!d) {
			return;
		}
		if (d.type !== 'low-dl-height') {
			return;
		}
		h = Number(d.height);
		if (!isFinite(h)) {
			return;
		}
		if (!(h >= 1)) {
			return;
		}
		h = Math.round(h);
		while (i !== frames.length) {
			frame = frames[i];
			i += 1;
			if (ev.source !== frame.contentWindow) {
				continue;
			}
			if (ev.origin !== originOf(frame.src)) {
				continue;
			}
			wrap = frame.parentNode;
			if (!wrap) {
				return;
			}
			wrap.setAttribute('data-measured', '1');
			wrap.style.minHeight = '0px';
			wrap.style.height = h + 'px';
			return;
		}
	}

	function mountAll() {
		var style;
		var nodes;
		var i = 0;
		var wrap;
		var frame;
		var src = resolveSrc();
		var title = resolveTitle();
		if (!src) {
			return;
		}
		if (!document.getElementById('low-dl-embed-style')) {
			style = document.createElement('style');
			style.id = 'low-dl-embed-style';
			style.textContent = css;
			document.head.appendChild(style);
		}
		nodes = document.querySelectorAll('.low-dl-embed:not([data-ready])');
		while (i !== nodes.length) {
			wrap = nodes[i];
			i += 1;
			if (wrap.getAttribute('data-ready') === '1') {
				continue;
			}
			wrap.setAttribute('data-ready', '1');
			frame = document.createElement('iframe');
			frame.src = src;
			frame.title = title;
			frame.setAttribute('loading', 'lazy');
			frame.setAttribute('allow', 'geolocation');
			frame.style.cssText = 'display:block;width:100%;height:100%;border:0';
			wrap.appendChild(frame);
			applyEstimate(wrap);
			watch(wrap);
			frames.push(frame);
		}
	}

	window.addEventListener('message', onMessage);
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', mountAll);
	} else {
		mountAll();
	}
})();
