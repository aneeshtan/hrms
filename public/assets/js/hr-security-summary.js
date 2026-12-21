/* The controls summary page: the Print button opens the browser's print dialogue. */
document.addEventListener('click', (event) => {
	if (event.target.closest('[data-security-print]')) {
		window.print();
	}
});
