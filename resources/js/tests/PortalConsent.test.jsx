import { afterEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import PortalConsent from '@/Components/PortalConsent';

const button = (name) => screen.getByRole('button', { name });
const checkbox = (name) => screen.getByRole('checkbox', { name });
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

describe('Public visitor consent', () => {
    it.each(['Google Analytics', 'Microsoft Clarity'])('can opt in to %s alone', (selected) => {
        const onChoose = vi.fn();
        const onChooseClarity = vi.fn();
        render(<PortalConsent choice={null} onChoose={onChoose} clarityChoice={null} onChooseClarity={onChooseClarity} />);

        expect(checkbox('Google Analytics')).not.toBeChecked();
        expect(checkbox('Microsoft Clarity')).not.toBeChecked();
        expect(checkbox('Microsoft Clarity')).toHaveAccessibleDescription(/session replays on public pages/);
        fireEvent.click(checkbox(selected));
        expect(onChoose).not.toHaveBeenCalled();
        expect(onChooseClarity).not.toHaveBeenCalled();
        fireEvent.click(button('Save choices'));
        expect(onChoose).toHaveBeenCalledExactlyOnceWith(selected === 'Google Analytics');
        expect(onChooseClarity).toHaveBeenCalledExactlyOnceWith(selected === 'Microsoft Clarity');
    });

    it('does not extend existing Google consent to Clarity or keep unsaved edits', () => {
        const onChoose = vi.fn();
        const onChooseClarity = vi.fn();
        render(<PortalConsent choice={true} onChoose={onChoose} clarityChoice={null} onChooseClarity={onChooseClarity} />);

        expect(checkbox('Google Analytics')).toBeChecked();
        expect(checkbox('Microsoft Clarity')).not.toBeChecked();
        fireEvent.click(checkbox('Microsoft Clarity'));
        fireEvent.keyDown(checkbox('Microsoft Clarity'), { key: 'Escape' });
        expect(onChooseClarity).not.toHaveBeenCalled();
        fireEvent.click(button('Analytics settings'));
        expect(checkbox('Microsoft Clarity')).not.toBeChecked();
        fireEvent.click(button('Save choices'));
        expect(onChoose).not.toHaveBeenCalled();
        expect(onChooseClarity).toHaveBeenCalledExactlyOnceWith(false);
    });

    it('can withdraw Clarity separately or decline both with one click', () => {
        const onChoose = vi.fn();
        const onChooseClarity = vi.fn();
        render(<PortalConsent choice={true} onChoose={onChoose} clarityChoice={true} onChooseClarity={onChooseClarity} />);

        fireEvent.click(button('Analytics settings'));
        fireEvent.click(checkbox('Microsoft Clarity'));
        fireEvent.click(button('Save choices'));
        expect(onChooseClarity).toHaveBeenCalledExactlyOnceWith(false);
        expect(onChoose).not.toHaveBeenCalled();
        fireEvent.click(button('Analytics settings'));
        fireEvent.click(button('Decline both'));
        expect(onChoose).toHaveBeenCalledExactlyOnceWith(false);
        expect(onChooseClarity).toHaveBeenCalledTimes(2);
        expect(onChooseClarity).toHaveBeenLastCalledWith(false);
    });

    it('offers Clarity by itself when Google is unavailable', () => {
        const onChooseClarity = vi.fn();
        render(<PortalConsent googleAvailable={false} clarityChoice={null} onChooseClarity={onChooseClarity} />);

        expect(screen.queryByText('Google Analytics')).toBeNull();
        expect(checkbox('Microsoft Clarity')).not.toBeChecked();
        fireEvent.click(button('Decline Clarity'));
        expect(onChooseClarity).toHaveBeenCalledExactlyOnceWith(false);
    });
});
