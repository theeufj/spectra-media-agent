import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, within } from '@testing-library/react';
import { router } from '@inertiajs/react';
import AgentLayout from '@/Layouts/AgentLayout';
import Discover from '@/Pages/Agents/Discover';
import ConfirmPassword from '@/Pages/Auth/ConfirmPassword';
import ForgotPassword from '@/Pages/Auth/ForgotPassword';
import Login from '@/Pages/Auth/Login';
import ResetPassword from '@/Pages/Auth/ResetPassword';
import Privacy from '@/Pages/Legal/Privacy';
import Terms from '@/Pages/Legal/Terms';

const page = vi.hoisted(() => ({ props: {} }));
vi.mock('@inertiajs/react', async (original) => ({
    ...await original(), Head: () => null, usePage: () => page,
}));

const first = { id: 1, uuid: 'city', name: 'City Cycles' };
const second = { id: 2, uuid: 'park', name: 'River Park' };
const link = (name) => screen.getByRole('link', { name });

beforeEach(() => {
    page.props = { auth: { user: null } };
    vi.stubGlobal('route', (name, param) => '/' + name + (param ? '/' + param : ''));
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'visit').mockImplementation(() => {});
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.unstubAllGlobals();
});

describe('agent portal navigation', () => {
    it('shows only invited sign-in options, even when the old invite flag is missing', () => {
        page.props.errors = { email: 'Open your invitation first.' };
        render(<Login enabledPlatforms={[{ slug: 'google' }, { slug: 'other' }]} canResetPassword />);
        expect(link('Sign in with Google')).toHaveAttribute('href', '/google.redirect');
        expect(link('Forgot password?')).toHaveAttribute('href', '/password.request');
        expect(screen.getByRole('alert')).toHaveTextContent('Open your invitation first.');
        expect(screen.getByRole('button', { name: 'Sign in' })).toBeEnabled();
        expect(screen.queryByText(/register|create one free|pricing|sign in with other/i)).toBeNull();
    });

    it('requires a fresh Turnstile token after a password failure and leaves Google sign-in available', async () => {
        page.props.turnstileSiteKey = 'test';
        const widget = { render: vi.fn().mockReturnValue('id'), remove: vi.fn() };
        vi.stubGlobal('turnstile', widget);
        render(<Login enabledPlatforms={[{ slug: 'google' }]} />);
        const submit = screen.getByRole('button', { name: 'Sign in' });
        expect(submit).toBeDisabled();
        expect(link('Sign in with Google')).toHaveAttribute('href', '/google.redirect');
        expect(widget.render.mock.lastCall[1]).not.toHaveProperty('action');
        fireEvent.change(screen.getByLabelText('Email'), { target: { value: 'owner@example.test' } });
        fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'first' } });
        act(() => widget.render.mock.lastCall[1].callback('used-token'));
        fireEvent.click(submit);
        const options = router.post.mock.calls[0][2];
        await act(async () => {
            await options.onError({ email: 'Check your credentials' });
            options.onFinish();
        });
        expect(widget.remove).toHaveBeenCalledWith('id');
        expect(widget.render).toHaveBeenCalledTimes(2);
        expect(screen.getByLabelText('Password')).toHaveValue('');
        expect(submit).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'second' } });
        act(() => widget.render.mock.lastCall[1].callback('fresh-token'));
        fireEvent.click(submit);
        expect(router.post.mock.lastCall[1]).toMatchObject({
            email: 'owner@example.test', password: 'second', cf_turnstile_response: 'fresh-token',
        });
    });

    it('retains password recovery and confirmation without any sign-up links', () => {
        const email = 'owner@example.test';
        const { rerender } = render(<ForgotPassword />);
        expect(link('Back to sign in')).toHaveAttribute('href', '/login');
        fireEvent.change(screen.getByLabelText('Email'), { target: { value: email } });
        fireEvent.click(screen.getByRole('button', { name: 'Send reset link' }));
        expect(router.post).toHaveBeenLastCalledWith('/password.email', { email }, expect.anything());

        rerender(<ResetPassword email={email} token="reset-test" />);
        fireEvent.change(screen.getByLabelText('New password'), { target: { value: 'sample' } });
        fireEvent.change(screen.getByLabelText('Confirm new password'), { target: { value: 'sample' } });
        fireEvent.click(screen.getByRole('button', { name: 'Reset password' }));
        expect(router.post).toHaveBeenLastCalledWith('/password.store', {
            email, token: 'reset-test', password: 'sample', password_confirmation: 'sample',
        }, expect.anything());

        rerender(<ConfirmPassword />);
        fireEvent.change(screen.getByLabelText('Password'), { target: { value: 'sample' } });
        fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
        expect(router.post).toHaveBeenLastCalledWith('/password.confirm', { password: 'sample' }, expect.anything());
    });

    it('sends the admin to businesses and offers access only to their own workspace', () => {
        page.props.auth.user = { isAdmin: true, customers: [first] };
        render(<Discover />);
        expect(link('Manage businesses')).toHaveAttribute('href', '/admin.agents.index');
        const nav = within(screen.getByRole('navigation'));
        expect(nav.getByRole('link', { name: 'Businesses' })).toHaveAttribute('href', '/admin.agents.index');
        expect(nav.getByRole('link', { name: 'My agents' })).toHaveAttribute('href', '/agents.workspace/city');
        fireEvent.click(nav.getByRole('button', { name: 'Sign out' }));
        expect(router.visit).toHaveBeenCalledWith('/logout', expect.objectContaining({ method: 'post' }));
    });

    it('opens an owner’s active business directly and switches using public UUIDs', () => {
        page.props.auth.user = { customers: [first, second], active_customer: second };
        const { rerender } = render(<Discover />);
        expect(link('Open workspace')).toHaveAttribute('href', '/agents.workspace/park');
        expect(screen.queryByRole('link', { name: 'Businesses' })).toBeNull();
        rerender(<AgentLayout businessUuid={first.uuid} />);
        const select = screen.getByRole('combobox', { name: 'Switch business' });
        expect(select).toHaveValue(first.uuid);
        fireEvent.change(select, { target: { value: second.uuid } });
        expect(router.post).toHaveBeenCalledExactlyOnceWith('/customers.switch/park');
    });

    it('never infers membership or opens advertising from a stale session', () => {
        page.props.auth.user = { customers: [], active_customer: { ...first, advertising_enabled: true } };
        render(<Discover />);
        expect(screen.getByText(/Open the invitation in your email/)).toBeVisible();
        expect(screen.queryByRole('link', { name: /workspace|advertising|my agents/i })).toBeNull();
    });

    it.each([Privacy, Terms])('keeps the legal document and sign-in in the agent layout', (Page) => {
        render(<Page legalContent='<h1>Workspace document</h1><section id="google-data">Google data</section>' />);
        expect(screen.getByRole('heading', { name: 'Workspace document' })).toBeVisible();
        expect(screen.getByText('Google data')).toHaveAttribute('id', 'google-data');
        expect(link('Sign in')).toHaveAttribute('href', '/login');
        expect(link('Privacy')).toHaveAttribute('href', '/privacy');
        expect(link('Terms')).toHaveAttribute('href', '/terms');
        expect(screen.queryByText(/pricing|campaigns|billing|register/i)).toBeNull();
    });
});
