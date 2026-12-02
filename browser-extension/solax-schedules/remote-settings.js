const cloudFieldLabels =
{
	startTime: /^charge start time$/i,
	endTime: /^charge end time$/i,
	maxCapacity: /^charge max (?:capacity|capatity)(?:\s*\(%\))?$/i
};

const loadingSelector = '.van-toast--loading';
const noticeSelector = '.van-toast:not(.van-toast--loading), .van-dialog';
const cloudResponseTimeout = 35000;
const fieldNames = { startTime: 'Start time', endTime: 'End time', maxCapacity: 'Max charge' };
let workModeBusy = false;
let workModeDeadline = 0;

class CloudResponseError extends Error {}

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

function waitForInterface(check, message, timeout, trigger, ErrorType = Error)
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
		const timer = setTimeout(() => finish(reject, new ErrorType(message)), timeout);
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

async function runCloudCommand(serial, button, result, timeoutMessage)
{
	const remainingTime = () =>
	{
		const remaining = workModeDeadline - Date.now();

		if (remaining <= 0)
		{
			throw new Error('The SolaX operation ran out of time. Read the current windows before trying again.');
		}

		return Math.min(cloudResponseTimeout, remaining);
	};

	await waitForInterface(() => !visibleMatches(loadingSelector).length, 'The SolaX window is still busy. Reopen Work Mode if it stays on Loading.', remainingTime());

	const previousNotices = new Map(visibleMatches(noticeSelector).map(node => [node, node.textContent.trim()]));
	let started = false;

	return waitForInterface(() =>
	{
		requireWorkMode(serial);
		const activeNotices = visibleMatches(noticeSelector);

		for (const node of previousNotices.keys())
		{
			if (!activeNotices.includes(node))
			{
				previousNotices.delete(node);
			}
		}

		if (visibleMatches(loadingSelector).length)
		{
			started = true;
			return;
		}

		const notices = activeNotices.filter(node => previousNotices.get(node) !== node.textContent.trim());

		for (const notice of notices)
		{
			const message = notice.textContent.trim();

			if (/login has expired|please log in|please sign in/i.test(message))
			{
				throw new Error('Your SolaX Cloud session expired. Sign in again and reopen Work Mode.');
			}

			if (/importing safety regulations|try again later/i.test(message))
			{
				throw new CloudResponseError('SolaX Cloud reported the inverter was busy.');
			}

			if (/did not respond|no response|network error|timed? out|timeout|system exception/i.test(message))
			{
				throw new CloudResponseError('SolaX Cloud could not get a response from the inverter.');
			}

			if (notice.matches('.van-toast--fail, .van-dialog'))
			{
				throw new CloudResponseError('SolaX Cloud reported that the request failed.');
			}
		}

		return result(started, notices);
	}, timeoutMessage, remainingTime(), () =>
	{
		requireWorkMode(serial);
		remainingTime();
		button.click();
	}, CloudResponseError);
}

function refreshCloudWindows(serial)
{
	requireWorkMode(serial);
	const button = singleMatch(visibleMatches('.base-navbar .van-icon-replay'), 'The Work Mode refresh button is unavailable.');

	return runCloudCommand(serial, button, started => started ? readDisplayedWindows(serial) : null, 'SolaX did not return fresh charging windows in time.');
}

async function readCloudWindows(serial, accept = () => true, delays = [0, 2500])
{
	let windows;
	let lastError;

	for (const delay of delays)
	{
		if (delay)
		{
			await new Promise(resolve => setTimeout(resolve, delay));
		}

		try
		{
			windows = await refreshCloudWindows(serial);
		}
		catch (error)
		{
			if (!(error instanceof CloudResponseError))
			{
				throw error;
			}

			lastError = error;
			continue;
		}

		if (accept(windows))
		{
			return windows;
		}
	}

	if (!windows)
	{
		throw lastError;
	}

	return windows;
}

async function selectTime(input, desired)
{
	const pickerSelector = '.van-datetime-picker';

	if (visibleMatches(pickerSelector).length)
	{
		throw new Error('Close the time picker in the SolaX window and try again.');
	}

	const picker = await waitForInterface(() => visibleMatches(pickerSelector)[0], 'The SolaX time picker did not open.', 6000, () => input.click());
	const columns = visibleMatches('.van-picker-column', picker);

	if (columns.length !== 2)
	{
		throw new Error('The SolaX time picker did not show separate hour and minute controls.');
	}

	const parts = desired.split(':');

	for (const [index, column] of columns.entries())
	{
		const option = singleMatch(visibleMatches('.van-picker-column__item', column).filter(item => item.textContent.trim() === parts[index]), 'The SolaX time picker did not offer the requested value.');

		if (!option.matches('.van-picker-column__item--selected'))
		{
			await waitForInterface(() => option.matches('.van-picker-column__item--selected'), 'Could not select the requested SolaX time.', 6000, () => option.click());
		}
	}

	const confirm = singleMatch(visibleMatches('.van-picker__confirm', picker), 'The SolaX time picker’s Confirm button is unavailable.');
	await waitForInterface(() => input.value === desired && !visibleMatches(pickerSelector).length, 'The SolaX time did not match the requested value.', 6000, () => confirm.click());
}

async function setCloudField(serial, number, field, value)
{
	requireWorkMode(serial);
	const row = windowRows(number)[field];
	const input = fieldInput(row);
	const save = singleMatch(visibleMatches('button', row).filter(button => button.textContent.trim() === 'Save' && !button.disabled), 'The Save button for this SolaX setting is unavailable.');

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

	await runCloudCommand(serial, save, (started, notices) => notices.some(node => node.matches('.van-toast--success')), 'SolaX did not confirm the setting in time.');
}

async function handleWorkModeRequest(request)
{
	const { serial } = request;
	const scheduled = request.type === 'scheduledSave';
	const windowNumber = scheduled ? 1 : request.windowNumber;
	const current = await readCloudWindows(serial);

	if (request.type === 'read')
	{
		return { windows: current };
	}

	if (!scheduled && changedFields(request.previous, current[windowNumber]).length)
	{
		return { windows: current, error: 'This window changed in SolaX Cloud. Review the values just read back before saving again.' };
	}

	const desired = scheduled ? normaliseWindow({ startTime: request.startTime, endTime: request.endTime, maxCapacity: current[1].maxCapacity }) : request.desired;
	const fields = scheduled ? ['startTime', 'endTime'] : chargingFields;

	let windows = current;

	for (const field of fields.filter(field => windows[windowNumber][field] !== desired[field]))
	{
		let responseError = null;

		try
		{
			await setCloudField(serial, windowNumber, field, desired[field]);
		}
		catch (error)
		{
			if (!(error instanceof CloudResponseError))
			{
				throw new Error(fieldNames[field]+': '+describeError(error)+' Read both windows to check which settings were applied.');
			}

			responseError = error;
		}

		// The receipt can arrive before the setting, or an applied write can lose its receipt.
		try
		{
			windows = await readCloudWindows(serial, readback => readback[windowNumber][field] === desired[field], [0, 2500, 6000]);
		}
		catch (error)
		{
			throw new Error(fieldNames[field]+' could not be verified. '+describeError(error)+' Read both windows to check which settings were applied.');
		}

		if (windows[windowNumber][field] !== desired[field])
		{
			const unit = field === 'maxCapacity' ? '%' : '';
			const reason = responseError ? responseError.message+' ' : '';
			return { windows, error: reason+fieldNames[field]+' was not confirmed. SolaX reported '+windows[windowNumber][field]+unit+' after the save.' };
		}
	}

	if (fields.some(field => windows[windowNumber][field] !== desired[field]))
	{
		return { windows, error: 'SolaX reported a different window after the save. Review the values just read back.' };
	}

	return { windows };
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

	if (!['read', 'save', 'scheduledSave'].includes(request?.type))
	{
		return;
	}

	if (workModeBusy)
	{
		respond({ error: 'A SolaX request is already running in this Work Mode window.' });
		return;
	}

	workModeBusy = true;
	const deadline = Date.now() + 220000;
	workModeDeadline = request.type === 'scheduledSave' ? Math.min(deadline, request.deadline) : deadline;

	if (!Number.isFinite(workModeDeadline))
	{
		workModeBusy = false;
		respond({ error: 'The scheduled update did not include a valid deadline.' });

		return;
	}

	handleWorkModeRequest(request).finally(() => { workModeBusy = false; }).then(respond, error => respond({ error: describeError(error) }));

	return true;
});
