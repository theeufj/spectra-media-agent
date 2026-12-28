import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import PortalConsent from '@/Components/PortalConsent';

const button = (name) => screen.getByRole('button', { name });
afterEach(cleanup);

describe('Portal analytics preferences', () => {
    it('offers equal choices without assuming consent from a visit or dismissal', () => {
        const onChoose = vi.fn();
        render(<PortalConsent choice={null} onChoose={onChoose} />);

        expect(screen.getByRole('link', { name: 'Privacy policy' })).toHaveAttribute('href', '/privacy-policy#site-analytics');
        expect(button('Allow analytics')).toBeVisible();
        expect(button('Decline analytics')).toBeVisible();
        fireEvent.click(button('Close analytics settings'));
        expect(onChoose).not.toHaveBeenCalled();
        fireEvent.click(button('Analytics settings'));
        fireEvent.click(button('Decline analytics'));
        expect(onChoose).toHaveBeenCalledExactlyOnceWith(false);
    });

    it.each([true, false])('lets people change a saved choice of %s', (choice) => {
        const onChoose = vi.fn();
        render(<PortalConsent choice={choice} onChoose={onChoose} />);
        expect(screen.queryByRole('region', { name: 'Analytics settings' })).toBeNull();

        fireEvent.click(button('Analytics settings'));
        expect(screen.getByText(`Analytics cookies are ${choice ? 'on' : 'off'}`)).toBeVisible();
        expect(onChoose).not.toHaveBeenCalled();
        fireEvent.click(button(choice ? 'Decline analytics' : 'Allow analytics'));
        expect(onChoose).toHaveBeenCalledExactlyOnceWith(!choice);
        expect(button('Analytics settings')).toBeVisible();
    });
});
