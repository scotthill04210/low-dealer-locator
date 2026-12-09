(function () {
	if (window.__lowDlEmbedLoaded) {
		return;
	}
	window.__lowDlEmbedLoaded = true;

	var scriptEl = document.currentScript;
	var iframeSrc = 'https://alliance360.southeastpropane.org/?low_dl_embed=1';
	var iframeTitle = 'Dealer locator';
	var css = '.low-dl-embed{width:100%;position:relative;transition:height .15s ease}.low-dl-embed iframe{display:block;width:100%;height:100%;border:0}';
	var frames = [];

	try {
		if (scriptEl && scriptEl.src) {
			iframeSrc = new URL(scriptEl.src).origin + '/?low_dl_embed=1';
		}
	} catch (err) {}

	function originOf(src) {
		try {
			return new URL(src, location.href).origin;
		} catch (err2) {
			return '';
		}
	}

	var viewportFrame = 0;

	function sendViewport(wrap, frame) {
		var rect;
		var origin;
		if (!wrap || !frame || !frame.contentWindow) {
			return;
		}
		if (wrap.getAttribute('data-sticky') === '0') {
			return;
		}
		origin = originOf(frame.src);
		if (!origin) {
			return;
		}
		rect = frame.getBoundingClientRect();
		frame.contentWindow.postMessage({
			type: 'low-dl-viewport',
			scrolled: Math.max(0, -rect.top),
			viewport: window.innerHeight,
			offset: Number(wrap.getAttribute('data-sticky-offset')) || 0
		}, origin);
	}

	function scheduleViewport() {
		if (viewportFrame) {
			return;
		}
		viewportFrame = window.requestAnimationFrame(function () {
			var i = 0;
			var frame;
			var wrap;
			viewportFrame = 0;
			while (i !== frames.length) {
				frame = frames[i];
				i += 1;
				wrap = frame.parentNode;
				sendViewport(wrap, frame);
			}
		});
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
			sendViewport(wrap, frame);
			return;
		}
	}

	function mountAll() {
		var style;
		var nodes;
		var i = 0;
		var wrap;
		var frame;
		if (!iframeSrc) {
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
			frame.src = iframeSrc;
			frame.title = iframeTitle;
			frame.setAttribute('loading', 'lazy');
			frame.setAttribute('allow', 'geolocation');
			frame.style.cssText = 'display:block;width:100%;height:100%;border:0';
			wrap.appendChild(frame);
			frame.addEventListener('load', (function (boundWrap, boundFrame) {
				return function () {
					sendViewport(boundWrap, boundFrame);
				};
			})(wrap, frame));
			applyEstimate(wrap);
			watch(wrap);
			frames.push(frame);
		}
	}

	window.addEventListener('message', onMessage);
	window.addEventListener('scroll', scheduleViewport, { passive: true });
	window.addEventListener('resize', scheduleViewport, { passive: true });
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', mountAll);
	} else {
		mountAll();
	}
})();
