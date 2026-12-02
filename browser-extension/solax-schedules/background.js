importScripts('schedule.js');

const busyInverters = new Set();
const batteryOrigin = 'http://emoncms-helper.localhost';
const settingsPage = 'https://global.solaxcloud.com/blue/remoteSetting/*';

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

	if (busyInverters.has(serial))
	{
		throw new Error('A SolaX Cloud request for this inverter is already in progress.');
	}

	busyInverters.add(serial);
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
		busyInverters.delete(serial);
	}
}

chrome.runtime.onMessage.addListener((message, sender, respond) =>
{
	if (sender.id !== chrome.runtime.id || sender.frameId !== 0 || !sender.url || !['read', 'save'].includes(message?.type))
	{
		return;
	}

	const url = new URL(sender.url);
	if (url.origin !== batteryOrigin || url.pathname !== '/battery')
	{
		return;
	}

	sendToWorkMode(message).then(respond, error => respond({ error: describeError(error) }));

	return true;
});
