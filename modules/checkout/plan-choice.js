(() => {
	const form = document.querySelector('form[data-artnovo-plan-choice]');
	if (!form) return;
	const target = new URL(form.action);
	if (target.origin !== location.origin || target.username || target.password) return;
	let submitted = false;
	function choose(event) {
		if (event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		const link = event.target.closest?.('a[href]');
		if (!link || (link.target && link.target !== '_self') || link.hasAttribute('download')) return;
		let url;
		try { url = new URL(link.href); } catch { return; }
		const product = url.searchParams.get('artnovo_plan');
		if (url.origin !== target.origin || url.pathname !== target.pathname || url.username || url.password
			|| url.hash !== '#artnovo-order' || url.searchParams.get('artnovo_choose') !== '1'
			|| !/^[1-9][0-9]*$/.test(product ?? '')) return;
		event.preventDefault();
		if (submitted) return;
		submitted = true;
		form.elements.namedItem('artnovo_product').value = product;
		form.submit();
	}
	document.addEventListener('click', choose);
	// A restored source page can contain a spent action and an old selection revision.
	window.addEventListener('pageshow', (event) => {
		if (event.persisted) document.removeEventListener('click', choose);
	});
})();
