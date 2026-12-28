export const bookingDayExample = (day, currency) => ({
    day, revision: 1, currency,
    provider: [
        { reference: 'B123', status: 'confirmed', amount_cents: 10000, refunded_cents: 2500 },
        { reference: 'B124', status: 'pending', amount_cents: 8000 },
    ],
    website: [{ reference: 'B123', event_id: 'W321', kind: 'booking' }],
});
