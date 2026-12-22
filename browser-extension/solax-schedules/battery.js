(() =>
{
	const section = document.querySelector('#cloud-charging-windows[data-inverter-serial]');

	if (location.pathname !== '/battery' || !section)
	{
		return;
	}

	const serial = section.dataset.inverterSerial;
	const status = section.querySelector('[role="status"]');
	const readButton = section.querySelector('[data-read-charge-windows]');
	const pairForm = section.querySelector('[data-solax-schedule-pair]');
	const forms = new Map(Array.from(section.querySelectorAll('form[data-charge-window]'), form => [Number(form.dataset.chargeWindow), form]));
	const fieldsets = section.querySelectorAll('fieldset');
	const verified = new Map();
	let busy = false;

	const setStatus = (message, error = false) =>
	{
		status.textContent = message;
		status.classList.toggle('field-error', error);
	};

	const showWindow = (number, values) =>
	{
		const form = forms.get(number);
		const window = normaliseWindow(values);
		for (const field of chargingFields)
		{
			form.elements.namedItem(field).value = window[field];
		}

		verified.set(number, window);
	};

	const markManualChange = async () =>
	{
		if (!pairForm?.dataset.manualChangeUrl)
		{
			return;
		}

		try
		{
			const response = await fetch(pairForm.dataset.manualChangeUrl,
			{
				method: 'POST',
				body: new FormData(pairForm),
				mode: 'same-origin',
				redirect: 'error',
				signal: AbortSignal.timeout(5000)
			});

			if (!response.ok)
			{
				throw new Error('The app did not record the manual Window 1 change.');
			}
		}
		catch (error)
		{
			console.warn(describeError(error));
		}
	};

	const request = async (message, pending, onSuccess) =>
	{
		busy = true;
		readButton.disabled = true;
		fieldsets.forEach(fieldset => { fieldset.disabled = true; });
		setStatus(pending);
		const waiting = setTimeout(() => setStatus('Still waiting for SolaX Cloud. Leave the Work Mode window open.'), 12000);

		try
		{
			const result = await chrome.runtime.sendMessage({ ...message, serial });

			if (!result?.windows)
			{
				throw new Error(result?.error || 'The Chrome helper did not receive settings from SolaX Cloud.');
			}

			if (result.error)
			{
				showWindow(message.windowNumber, result.windows[message.windowNumber]);
				setStatus(result.error, true);
				return;
			}

			onSuccess(result.windows);
		}
		catch (error)
		{
			verified.clear();
			setStatus(describeError(error), true);
		}
		finally
		{
			clearTimeout(waiting);
			busy = false;
			readButton.disabled = false;
			fieldsets.forEach(fieldset => { fieldset.disabled = !verified.has(Number(fieldset.form.dataset.chargeWindow)); });
		}
	};

	readButton.addEventListener('click', event =>
	{
		if (!event.isTrusted || busy)
		{
			return;
		}

		request({ type: 'read' }, 'Reading both charging windows…', windows =>
		{
			showWindow(1, windows[1]);
			showWindow(2, windows[2]);
			setStatus('Both windows read from SolaX Cloud.');
		});
	});

	for (const [number, form] of forms)
	{
		form.addEventListener('submit', event =>
		{
			event.preventDefault();
			const previous = verified.get(number);

			if (!event.isTrusted || busy || !previous)
			{
				return;
			}

			let desired;

			try
			{
				desired = normaliseWindow(Object.fromEntries(new FormData(form)));
			}
			catch (error)
			{
				setStatus(describeError(error), true);
				return;
			}

			if (!changedFields(previous, desired).length)
			{
				setStatus('Window '+number+' already has these settings.');
				return;
			}

			request({ type: 'save', windowNumber: number, previous, desired }, 'Saving and verifying window '+number+'…', windows =>
			{
				showWindow(number, windows[number]);
				setStatus('Window '+number+' saved and verified in SolaX Cloud.');

				if (number === 1)
				{
					markManualChange();
				}
			});
		});
	}

	if (pairForm)
	{
		const pairButton = pairForm.querySelector('button');
		const pairStatus = pairForm.querySelector('[role="status"]');

		pairForm.addEventListener('submit', async event =>
		{
			event.preventDefault();

			if (!event.isTrusted || pairButton.disabled)
			{
				return;
			}

			pairButton.disabled = true;
			pairStatus.classList.remove('field-error');
			pairStatus.textContent = 'Connecting Chrome for automatic updates…';

			try
			{
				const response = await fetch('/battery/schedule/pair',
				{
					method: 'POST',
					body: new FormData(pairForm),
					headers: { Accept: 'application/json' },
					redirect: 'error',
					signal: AbortSignal.timeout(10000)
				});

				if (!response.ok)
				{
					throw new Error('Could not connect Chrome. Reload the signed-in Battery page and check the inverter configuration.');
				}

				const { token } = await response.json();
				const result = await chrome.runtime.sendMessage({ type: 'pairSchedule', token });

				if (!result?.connected)
				{
					throw new Error(result?.error || 'The Chrome helper did not confirm the connection.');
				}

				pairStatus.textContent = 'This Chrome profile is connected. Keep Chrome and the signed-in Work Mode window open.';
			}
			catch (error)
			{
				pairStatus.textContent = describeError(error);
				pairStatus.classList.add('field-error');
			}
			finally
			{
				pairButton.disabled = false;
			}
		});
		pairButton.disabled = false;
	}

	readButton.disabled = false;
	setStatus('Open Work Mode in SolaX Cloud and select Read windows.');
})();
