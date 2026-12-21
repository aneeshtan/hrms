/*
 * Clock-in from the phone on the Attendance page. The button asks the browser for the phone's place once, at the
 * moment of the punch, and posts it with its accuracy and the phone's clock. Nothing is tracked in between. A refusal
 * (no permission, no GPS, too rough, outside the site) is shown in words next to the button.
 */
(function () {
	const button = document.querySelector('[data-clock-button]');

	if (!button) {
		return;
	}

	const status = document.querySelector('[data-clock-status]');
	const form = button.closest('form');
	const token = form.querySelector('input[name="_token"]').value;
	const anywhere = button.hasAttribute('data-clock-anywhere');

	const say = (text, kind) => {
		status.textContent = text;
		status.classList.toggle('is-error', kind === 'error');
		status.classList.toggle('is-ok', kind === 'ok');
	};

	const send = (place) => {
		const body = new FormData();
		body.append('_token', token);
		body.append('client_time', String(Date.now()));

		if (place) {
			body.append('latitude', String(place.coords.latitude));
			body.append('longitude', String(place.coords.longitude));
			body.append('accuracy', String(place.coords.accuracy));
		}

		return fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' }, credentials: 'same-origin' })
			.then((response) => response.json().then((answer) => ({ ok: response.ok, answer })))
			.then(({ ok, answer }) => {
				if (ok && answer.ok) {
					say(answer.message, 'ok');
					button.textContent = answer.next === 'out' ? 'Clock out' : 'Clock in';
				} else {
					say(answer.message || 'The punch was not saved. Try again.', 'error');
				}
			})
			.catch(() => say('No connection. Your punch was not saved: try again when you are online.', 'error'))
			.finally(() => { button.disabled = false; });
	};

	form.addEventListener('submit', (event) => {
		event.preventDefault();
		button.disabled = true;

		if (!('geolocation' in navigator)) {
			if (anywhere) {
				send(null);

				return;
			}

			say('This browser cannot give your location, so you cannot clock in here. Use the door scanner.', 'error');
			button.disabled = false;

			return;
		}

		say('Finding your location…', null);
		navigator.geolocation.getCurrentPosition(
			(place) => send(place),
			(problem) => {
				if (anywhere) {
					send(null);

					return;
				}

				const reasons = {
					1: 'Location is blocked for this site. Allow location in your browser settings, then try again.',
					2: 'Your phone could not find its location (no GPS signal). Step outside or near a window and try again.',
					3: 'Finding your location took too long. Try again.',
				};
				say(reasons[problem.code] || 'Your location could not be read. Try again.', 'error');
				button.disabled = false;
			},
			{ enableHighAccuracy: true, timeout: 20000, maximumAge: 0 },
		);
	});
})();
