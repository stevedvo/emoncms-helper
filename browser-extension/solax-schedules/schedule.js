const chargingFields = ['startTime', 'endTime', 'maxCapacity'];
const inverterSerial = /^[a-z\d]{6,24}$/i;

function normaliseWindow(values)
{
	const time = /^(?:[01]\d|2[0-3]):[0-5]\d$/;
	const capacity = values?.maxCapacity;
	if (typeof values?.startTime !== 'string' || !time.test(values.startTime) || typeof values.endTime !== 'string' || !time.test(values.endTime) ||
		!['string', 'number'].includes(typeof capacity) || !/^\d{1,3}$/.test(String(capacity)) || Number(capacity) < 5 || Number(capacity) > 100)
	{
		throw new Error('Enter times in 24-hour format and a charge capacity from 5 to 100%.');
	}

	return { startTime: values.startTime, endTime: values.endTime, maxCapacity: Number(capacity) };
}

function changedFields(previous, next)
{
	return chargingFields.filter(field => previous[field] !== next[field]);
}

function describeError(error)
{
	return error instanceof Error ? error.message : 'Could not complete the SolaX Cloud request.';
}
