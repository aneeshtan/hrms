/* The payslip page: the Print button opens the browser's print dialogue. */
document.addEventListener('click', (event) => {
	const button = event.target.closest('[data-payslip-print]');

	if (button) {
		window.print();
	}
});
