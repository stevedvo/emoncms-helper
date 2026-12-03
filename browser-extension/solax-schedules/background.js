importScripts('schedule.js');

const busyInverters = new Set();
const batteryOrigin = 'http://emoncms-helper.localhost';
const settingsPage = 'https://global.solaxcloud.com/blue/remoteSetting/*';
const scheduleAlarm = 'solax-charging-schedule';
let polling = false;

async function openWorkMode(serial)
{
	const tabs = await chrome.tabs.query({ url: settingsPage });
	const identifyTabs = () => Promise.all(tabs.map(async tab =>
	{
		try
		{
			const popup = await chrome.tabs.sendMessage(tab.id, { type: 'identify' });
			return popup?.serial === serial ? tab.id : null;
		}
		catch
		{
			return null;
		}
	}));
	let available = await identifyTabs();
	if (tabs.length && available.every(id => id === null))
	{
		// A newly opened popup can exist before Chrome has injected its content script.
		await new Promise(resolve => setTimeout(resolve, 1000));
		available = await identifyTabs();
	}

	const matches = available.filter(id => id !== null);
	if (matches.length > 1)
	{
		throw new Error('Close duplicate Work Mode windows for this inverter, then try again.');
	}

	if (!matches.length)
	{
		throw new Error('Open this inverter’s Manage → Remote Settings → Work Mode in SolaX Cloud, then try again.');
	}

	return matches[0];
}

async function sendToWorkMode(message)
{
	const serial = typeof message.serial === 'string' ? message.serial.trim().toUpperCase() : '';
	if (!inverterSerial.test(serial))
	{
		throw new Error('The Battery page does not have a valid inverter serial number.');
	}

	let request = { type: 'read', serial };
	if (message.type === 'save')
	{
		if (![1, 2].includes(message.windowNumber))
		{
			throw new Error('Choose charging window 1 or 2.');
		}

		request =
		{
			type: 'save',
			serial,
			windowNumber: message.windowNumber,
			previous: normaliseWindow(message.previous),
			desired: normaliseWindow(message.desired)
		};
	}
	else if (message.type === 'scheduledSave')
	{
		request = { ...message, serial };
	}

	if (busyInverters.has(serial))
	{
		throw new Error('A SolaX Cloud request for this inverter is already in progress.');
	}

	busyInverters.add(serial);

	// A vendor command can outlast Chrome's idle timeout while the popup waits for the inverter.
	const keepAlive = setInterval(() => chrome.runtime.getPlatformInfo(), 20000);

	try
	{
		const tabId = await openWorkMode(serial);

		try
		{
			return await chrome.tabs.sendMessage(tabId, request);
		}
		catch
		{
			throw new Error('The SolaX window stopped responding. Reopen Work Mode and read its current settings.');
		}
	}
	finally
	{
		clearInterval(keepAlive);
		busyInverters.delete(serial);
	}
}

async function ensureScheduleAlarm()
{
	if (!await chrome.alarms.get(scheduleAlarm))
	{
		await chrome.alarms.create(scheduleAlarm, { periodInMinutes: 1 });
	}
}

async function pairSchedule(token)
{
	if (typeof token !== 'string' || !/^[a-f0-9]{64}$/.test(token))
	{
		throw new Error('The Battery page did not return a valid connection token.');
	}

	await chrome.storage.local.setAccessLevel({ accessLevel: 'TRUSTED_CONTEXTS' });
	await chrome.storage.local.set({ scheduleToken: token });
	await ensureScheduleAlarm();
	return { connected: true };
}

async function scheduleApi(action, token, body = {})
{
	const response = await fetch(`${batteryOrigin}/api/solax-schedule/${action}`,
	{
		method: 'POST',
		headers: { Authorization: `Bearer ${token}`, Accept: 'application/json', 'Content-Type': 'application/json' },
		body: JSON.stringify(body),
		credentials: 'omit',
		redirect: 'error',
		signal: AbortSignal.timeout(10000)
	});

	if (!response.ok)
	{
		throw new Error(`SolaX schedule ${action} returned HTTP ${response.status}.`);
	}

	return response.status === 204 ? null : response.json();
}

async function pollSchedule()
{
	if (polling || busyInverters.size)
	{
		return;
	}

	polling = true;

	try
	{
		const { scheduleToken } = await chrome.storage.local.get('scheduleToken');

		if (!scheduleToken)
		{
			return;
		}

		const task = await scheduleApi('claim', scheduleToken);

		if (!task)
		{
			return;
		}

		const result = { id: task.id, attempt: task.attempt };

		try
		{
			const readback = await sendToWorkMode({ type: 'scheduledSave', serial: task.serial, startTime: task.startTime, endTime: task.endTime, deadline: task.deadline * 1000 - 5000 });

			if (readback?.error || readback?.windows?.[1]?.startTime !== task.startTime || readback?.windows?.[1]?.endTime !== task.endTime)
			{
				throw new Error(readback?.error || 'SolaX did not confirm both Window 1 times.');
			}

			result.startTime = readback.windows[1].startTime;
			result.endTime = readback.windows[1].endTime;
		}
		catch (error)
		{
			result.error = describeError(error).slice(0, 500);
		}

		await scheduleApi('result', scheduleToken, result);
	}
	catch (error)
	{
		console.warn(describeError(error));
	}
	finally
	{
		polling = false;
	}
}

const startSchedulePolling = () => ensureScheduleAlarm().then(pollSchedule).catch(error => console.warn(describeError(error)));
chrome.runtime.onStartup.addListener(startSchedulePolling);
chrome.runtime.onInstalled.addListener(startSchedulePolling);

chrome.alarms.onAlarm.addListener(alarm =>
{
	if (alarm.name === scheduleAlarm)
	{
		pollSchedule();
	}
});

chrome.runtime.onMessage.addListener((message, sender, respond) =>
{
	if (sender.id !== chrome.runtime.id || sender.frameId !== 0 || !sender.url || !['read', 'save', 'pairSchedule'].includes(message?.type))
	{
		return;
	}

	const url = new URL(sender.url);

	if (url.origin !== batteryOrigin || url.pathname !== '/battery')
	{
		return;
	}

	const operation = message.type === 'pairSchedule' ? pairSchedule(message.token) : sendToWorkMode(message);
	operation.then(respond, error => respond({ error: describeError(error) }));

	return true;
});
