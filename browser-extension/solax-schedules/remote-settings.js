const cloudFieldLabels =
{
	startTime: /^charge start time$/i,
	endTime: /^charge end time$/i,
	maxCapacity: /^charge max (?:capacity|capatity)(?:\s*\(%\))?$/i
};
const loadingSelector = '.van-toast--loading';
let workModeBusy = false;

function workModeSerial()
{
	const [route, query] = location.hash.split('?');
	if (location.origin !== 'https://global.solaxcloud.com' || location.pathname !== '/blue/remoteSetting/' || route.toLowerCase() !== '#/workmode')
	{
		return null;
	}

	const params = new URLSearchParams(query);
	const serial = params.get('sn');
	return params.get('inverterType') === '3' && serial && inverterSerial.test(serial) ? serial.toUpperCase() : null;
}

function visibleMatches(selector, root = document)
{
	return Array.from(root.querySelectorAll(selector)).filter(node => node.getClientRects().length);
}

function singleMatch(elements, message)
{
	if (elements.length !== 1)
	{
		throw new Error(message);
	}

	return elements[0];
}

function windowRows(number)
{
	const label = new RegExp('^charge\\s*period\\s*'+number+'$', 'i');
	const heading = singleMatch(visibleMatches('.van-divider').filter(node => label.test(node.textContent.trim())),
		'Open the Work Mode section in Force Time Use mode so both charge periods are visible.');
	const rows = {};
	for (let row = heading.nextElementSibling; row && !row.matches('.van-divider'); row = row.nextElementSibling)
	{
		const text = row.querySelector(':scope > .pltxt')?.textContent.trim().replace(/\s+/g, ' ') || '';
		const field = chargingFields.find(key => cloudFieldLabels[key].test(text));
		if (field)
		{
			if (rows[field])
			{
				throw new Error('There is more than one '+text+' control in charge period '+number+'.');
			}

			rows[field] = row;
		}
	}

	if (!chargingFields.every(field => rows[field]))
	{
		throw new Error('SolaX Cloud did not show all three settings for charge period '+number+'.');
	}

	return rows;
}

function fieldInput(row)
{
	return singleMatch(visibleMatches('input', row), 'The SolaX settings field is unavailable.');
}

function requireWorkMode(serial)
{
	if (workModeSerial() !== serial)
	{
		throw new Error('The SolaX Work Mode window changed. Reopen it for the configured inverter.');
	}
}

function readDisplayedWindows(serial)
{
	requireWorkMode(serial);

	const windows = {};
	for (const number of [1, 2])
	{
		const rows = windowRows(number);
		const values = Object.fromEntries(chargingFields.map(field => [field, fieldInput(rows[field]).value]));
		if (Object.values(values).includes(''))
		{
			return null;
		}

		windows[number] = normaliseWindow(values);
	}

	return windows;
}

function waitForInterface(check, message, timeout, trigger)
{
	return new Promise((resolve, reject) =>
	{
		const finish = (settle, value) =>
		{
			observer.disconnect();
			clearTimeout(timer);
			settle(value);
		};
		const inspect = () =>
		{
			try
			{
				const result = check();
				if (result)
				{
					finish(resolve, result);
				}
			}
			catch (error)
			{
				finish(reject, error);
			}
		};
		const observer = new MutationObserver(inspect);
		const timer = setTimeout(() => finish(reject, new Error(message)), timeout);
		observer.observe(document.body, { subtree: true, childList: true, attributes: true, characterData: true });
		try
		{
			trigger?.();
			inspect();
		}
		catch (error)
		{
			finish(reject, error);
		}
	});
}

async function runCloudCommand(button, result, timeoutMessage)
{
	await waitForInterface(() => !visibleMatches(loadingSelector).length, 'The SolaX window is busy. Wait for it to finish, then try again.', 12000);

	let started = false;
	return waitForInterface(() =>
	{
		if (visibleMatches(loadingSelector).length)
		{
			started = true;
			return;
		}

		if (started && visibleMatches('.van-toast--fail, .van-dialog').length)
		{
			throw new Error('SolaX Cloud reported an error. Check its Work Mode window.');
		}

		return started ? result() : null;
	}, timeoutMessage, 18000, () => button.click());
}

function refreshCloudWindows(serial)
{
	requireWorkMode(serial);
	const button = singleMatch(visibleMatches('.base-navbar .van-icon-replay'), 'The Work Mode refresh button is unavailable.');

	return runCloudCommand(button, () => readDisplayedWindows(serial), 'SolaX did not return fresh charging windows in time.');
}

async function selectTime(input, desired)
{
	const pickerSelector = '.van-datetime-picker';
	if (visibleMatches(pickerSelector).length)
	{
		throw new Error('Close the time picker in the SolaX window and try again.');
	}

	const picker = await waitForInterface(() => visibleMatches(pickerSelector)[0], 'The SolaX time picker did not open.', 3500, () => input.click());
	const columns = visibleMatches('.van-picker-column', picker);
	if (columns.length !== 2)
	{
		throw new Error('The SolaX time picker did not show separate hour and minute controls.');
	}

	const parts = desired.split(':');
	for (const [index, column] of columns.entries())
	{
		const option = singleMatch(visibleMatches('.van-picker-column__item', column).filter(item => item.textContent.trim() === parts[index]),
			'The SolaX time picker did not offer the requested value.');
		if (!option.matches('.van-picker-column__item--selected'))
		{
			await waitForInterface(() => option.matches('.van-picker-column__item--selected'), 'Could not select the requested SolaX time.', 3500, () => option.click());
		}
	}

	const confirm = singleMatch(visibleMatches('.van-picker__confirm', picker), 'The SolaX time picker’s Confirm button is unavailable.');
	await waitForInterface(() => input.value === desired && !visibleMatches(pickerSelector).length, 'The SolaX time did not match the requested value.', 3500, () => confirm.click());
}

async function setCloudField(serial, number, field, value)
{
	requireWorkMode(serial);
	const row = windowRows(number)[field];
	const input = fieldInput(row);
	const save = singleMatch(visibleMatches('button', row).filter(button => button.textContent.trim() === 'Save' && !button.disabled),
		'The Save button for this SolaX setting is unavailable.');

	if (field === 'maxCapacity')
	{
		if (input.disabled || input.readOnly)
		{
			throw new Error('The SolaX charge capacity field is read-only.');
		}

		input.value = String(value);
		input.dispatchEvent(new Event('input', { bubbles: true }));
	}
	else
	{
		await selectTime(input, value);
	}

	requireWorkMode(serial);
	if (input.value !== String(value))
	{
		throw new Error('The SolaX field did not match the requested value before saving.');
	}

	await runCloudCommand(save, () => visibleMatches('.van-toast--success').length, 'SolaX did not confirm the setting in time.');
}

async function handleWorkModeRequest(request)
{
	const { serial, windowNumber, previous, desired } = request;
	const current = await refreshCloudWindows(serial);
	if (request.type === 'read')
	{
		return { windows: current };
	}

	if (changedFields(previous, current[windowNumber]).length)
	{
		throw new Error('This window changed in SolaX Cloud. Read the latest values before saving again.');
	}

	try
	{
		for (const field of changedFields(current[windowNumber], desired))
		{
			await setCloudField(serial, windowNumber, field, desired[field]);
		}

		const windows = await refreshCloudWindows(serial);
		if (changedFields(desired, windows[windowNumber]).length)
		{
			throw new Error('The settings reported after refresh differ from the requested values.');
		}

		return { windows };
	}
	catch (error)
	{
		throw new Error(describeError(error)+' Read both windows to check which settings were applied.');
	}
}

chrome.runtime.onMessage.addListener((request, sender, respond) =>
{
	if (sender.id !== chrome.runtime.id || sender.tab)
	{
		return;
	}

	if (request?.type === 'identify')
	{
		respond({ serial: workModeSerial() });
		return;
	}

	if (!['read', 'save'].includes(request?.type))
	{
		return;
	}

	if (workModeBusy)
	{
		respond({ error: 'A SolaX request is already running in this Work Mode window.' });
		return;
	}

	workModeBusy = true;
	handleWorkModeRequest(request).finally(() => { workModeBusy = false; })
		.then(respond, error => respond({ error: describeError(error) }));

	return true;
});
