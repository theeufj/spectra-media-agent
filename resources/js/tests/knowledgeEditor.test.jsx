import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import { router, usePage } from '@inertiajs/react';
import KnowledgeEditor from '@/Pages/Agents/KnowledgeEditor';

vi.mock('@/Layouts/AgentLayout', () => ({ default: ({ children }) => <main>{children}</main> }));
vi.mock('@inertiajs/react', async original => ({
    ...await original(), Head: () => null, usePage: vi.fn(() => ({ props: {} })),
}));

const copy = {
    title: 'Check your reports', summary: 'Check the time window before comparing two sales reports.',
    sections: [['Check the dates', 'Use the same dates and currency for both reports.']],
};
const live = {
    id: 2, title: copy.title, slug: 'reports', section: 'faqs', topic: 'analytics', live: true, due: true,
    auto_refresh: false, status: 'live', version: 7, url: '/learn/faqs/reports', review_due_at: '2027-01-01',
    brief: 'Explain why a reporting period matters.', published: copy, draft: null, seo: null,
};
const draft = { ...live, status: 'draft', draft: { ...copy, title: 'Compare two reports' },
    seo: { score: 87, issues: [{ title: 'Title', detail: 'Short title', recommendation: 'Give the reader a more specific question.' }] } };
const page = selected => <KnowledgeEditor entries={[live, { ...live, id: 3, title: 'Public access', due: false, topic: 'agents', status: 'queued' }]}
    topics={{ analytics: 'Analytics', agents: 'AI agents' }}
    sections={{ faqs: 'FAQs', 'service-faqs': 'Service FAQs', 'how-to': 'How-to guides' }} selected={selected} />;
const button = name => screen.getByRole('button', { name });
const change = (label, value) => fireEvent.change(screen.getByLabelText(label), { target: { value } });
const expectAction = (action, data = {}) => expect(router.post).toHaveBeenLastCalledWith(
    '/__route__/admin.learn.update/2', { version: live.version, action, ...data }, expect.any(Object),
);

beforeEach(() => {
    vi.spyOn(router, 'post').mockImplementation(() => {});
    vi.spyOn(router, 'reload').mockImplementation(() => {});
});
afterEach(() => {
    cleanup();
    vi.restoreAllMocks();
    vi.clearAllMocks();
});

describe('Knowledge hub editor', () => {
    it('searches or filters articles locally and submits only a public brief for a new private draft', () => {
        render(page(null));
        const result = () => screen.queryByRole('link', { name: /Public access/ });
        expect(result()).toHaveAttribute('href', '/__route__/admin.learn.edit/3');
        change('Search articles', 'analytics');
        expect(result()).toBeNull();
        change('Search articles', '');
        change('Filter by status', 'due');
        expect(result()).toBeNull();
        expect(screen.getByRole('link', { name: /Check your reports/ })).toBeVisible();
        expect(screen.getByText(/Leave out customer data/)).toBeVisible();
        change(/^Section/, 'how-to');
        change(/^Topic/, 'agents');
        change('Article address', 'read-a-report');
        change('Brief for Content Marketing Manager', live.brief);
        fireEvent.click(button('Generate first draft'));
        expect(router.post).toHaveBeenCalledWith('/__route__/admin.learn.store',
            { section: 'how-to', topic: 'agents', slug: 'read-a-report', brief: live.brief }, expect.any(Object));
    });

    it.each([
        [0, '0 checks to review'],
        [1, '1 check to review'],
        [2, '2 checks to review'],
    ])('formats an SEO count of %i in the editor and publication preview', (count, label) => {
        const issues = Array(count).fill(draft.seo.issues[0]);
        render(page({ ...draft, seo: { score: 95, issues } }));
        const summary = `SEO Auditor · 95/100 · ${label}`;
        expect(screen.getByText(summary)).toBeVisible();
        fireEvent.click(button('Review for publication'));
        expect(screen.getByText(summary)).toBeVisible();
    });

    it('explains automatic draft refresh before a new article goes live', () => {
        render(page({ ...draft, live: false, published: null }));
        fireEvent.click(button('Review for publication'));
        expect(screen.getByText(/Publishing turns on automatic refresh/)).toBeVisible();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('previews only the saved draft and requires a separate approval that sends the version alone', () => {
        render(page(draft));
        expect(screen.queryByText('Generate draft')).toBeNull();
        expect(screen.queryByText('Withdraw article')).toBeNull();
        expect(screen.queryByText('Mark reviewed for 90 days')).toBeNull();
        expect(screen.getByText('Give the reader a more specific question.')).toBeInTheDocument();
        fireEvent.click(button('Review for publication'));
        expect(screen.getByRole('heading', { name: draft.draft.title })).toBeVisible();
        expect(screen.getByText('Published version')).toBeVisible();
        expect(screen.queryByText(/Publishing turns on automatic refresh/)).toBeNull();
        expect(screen.getAllByText(copy.sections[0][1]).some(element => element.closest('details') === null)).toBeTruthy();
        fireEvent.click(button('Back to editing'));
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Review for publication'));
        fireEvent.click(button('Approve and publish'));
        expectAction('publish');
    });

    it('blocks destructive actions while editing and saves all sections without changing the published version', () => {
        render(page(draft));
        change('Title', 'A better question');
        for (const text of ['Review for publication', 'Discard draft', 'Turn on automatic refresh']) expect(button(text)).toBeDisabled();
        fireEvent.click(button('Undo unsaved edits'));
        expect(screen.getByLabelText('Title')).toHaveValue(draft.draft.title);
        fireEvent.click(button('Add section'));
        change('Heading 2', 'Read the notes');
        change('Paragraph 2', 'Check the listed sources for any errors.');
        fireEvent.click(button('Save private draft'));
        expectAction('save', { brief: live.brief, draft: { ...draft.draft,
            sections: [...copy.sections, ['Read the notes', 'Check the listed sources for any errors.']] } });
    });

    it('uses the saved copy as an editable starting point and protects unsaved text from generation', () => {
        render(page(live));
        expect(screen.getByLabelText('Title')).toHaveValue(copy.title);
        change('Title', 'Private revision');
        expect(button('Generate draft')).toBeDisabled();
        expect(button('Withdraw article')).toBeDisabled();
        fireEvent.click(button('Undo unsaved edits'));
        const brief = 'Describe which sources can be used.';
        change('Brief for Content Marketing Manager', brief);
        fireEvent.click(button('Generate draft'));
        expectAction('generate', { brief });
    });

    it('lets published copy stand in for a brief, including when an administrator updates it manually', () => {
        const { rerender } = render(page({ ...live, brief: null }));
        expect(screen.getByLabelText('Brief for Content Marketing Manager')).not.toBeRequired();
        fireEvent.click(button('Generate draft'));
        expectAction('generate', { brief: '' });
        change('Title', 'A different question');
        fireEvent.click(button('Save private draft'));
        expectAction('save', { brief: '', draft: { ...copy, title: 'A different question' } });
        rerender(page(null));
        expect(screen.getByLabelText('Brief for Content Marketing Manager')).toBeRequired();
    });

    it('does not render unexpected error objects or continue old edits after a version change', () => {
        usePage.mockReturnValueOnce({ props: { flash: { error: { details: 'Private exception message' } } } });
        const { rerender } = render(page(draft));
        expect(screen.getByRole('alert')).toHaveTextContent('We could not complete this request');
        expect(screen.queryByText('Private exception message')).toBeNull();
        change('Title', 'Old unsaved revision');
        rerender(page({ ...draft, version: 8, draft: { ...copy, title: 'Replacement draft' } }));
        expect(screen.getByLabelText('Title')).toHaveValue('Replacement draft');
        fireEvent.click(button('Review for publication'));
        fireEvent.click(button('Approve and publish'));
        expectAction('publish', { version: 8 });
    });

    it('shows a server validation error even when a version conflict resets the form', () => {
        usePage.mockReturnValueOnce({ props: { errors: { action: 'This article changed. Reload it before continuing.' } } });
        render(page(live));
        expect(screen.getByRole('alert')).toHaveTextContent('This article changed');
        expect(router.post).not.toHaveBeenCalled();
    });

    it('offers status checks and cancellation only until the queued job finishes', () => {
        render(page({ ...live, status: 'queued' }));
        expect(screen.queryByLabelText('Title')).toBeNull();
        expect(screen.queryByText('Withdraw article')).toBeNull();
        fireEvent.click(button('Refresh status'));
        expect(router.reload).toHaveBeenCalledWith({ only: ['entries', 'selected'] });
        fireEvent.click(button('Cancel generation'));
        expectAction('cancel');
    });

    it('supports manual recovery from failure and enforces three to eight steps for a guide', () => {
        render(page({ ...live, published: null, live: false, section: 'how-to', status: 'failed' }));
        expect(screen.getByRole('alert')).toHaveTextContent('could not generate');
        expect(screen.queryByText('Maintenance')).toBeNull();
        expect(screen.getByLabelText('Title')).toHaveValue('');
        expect(screen.getByLabelText('Heading 3')).toBeRequired();
        expect(screen.queryByText('Remove')).toBeNull();
        for (let i = 3; i < 8; i++) fireEvent.click(button('Add section'));
        expect(screen.queryByText('Add section')).toBeNull();
        fireEvent.click(button('Remove section 6'));
        expect(screen.queryByLabelText('Heading 8')).toBeNull();
        expect(button('Add section')).toBeVisible();
    });

    it('keeps the service questions and answers together on a six to eight question page', () => {
        const { rerender } = render(page(null));
        change(/^Section/, 'service-faqs');
        expect(screen.getByText(/six to eight buyer questions/)).toBeVisible();
        const service = { ...live, section: 'service-faqs' };
        rerender(page({ ...service, published: null, live: false, status: 'failed' }));
        expect(screen.getByLabelText('Question 6')).toBeRequired();
        expect(screen.getByLabelText('Answer 6')).toBeRequired();
        expect(screen.queryByText('Remove')).toBeNull();
        fireEvent.click(button('Add question'));
        fireEvent.click(button('Add question'));
        expect(screen.queryByText('Add question')).toBeNull();
        change('Question 8', 'What is included');
        expect(screen.getByLabelText('Question 8')).toBeInvalid();
        change('Question 8', 'What is included?');
        expect(screen.getByLabelText('Question 8')).toBeValid();
        fireEvent.click(button('Remove question 7'));
        expect(screen.getByLabelText('Question 7')).toHaveValue('What is included?');
        const published = { ...copy, sections: Array.from({ length: 6 }, (_, i) => [`Which report ${i}?`, copy.sections[0][1]]) };
        rerender(page({ ...service, published, draft: published, status: 'draft' }));
        expect(screen.getByText(/keeps the published questions in order/)).toBeVisible();
        fireEvent.click(button('Review for publication'));
        expect(screen.getByText(/official provider guidance/)).toBeVisible();
        expect(router.post).not.toHaveBeenCalled();
    });

    it('requires confirmation to withdraw or discard and keeps automatic maintenance separate', () => {
        usePage.mockReturnValueOnce({ props: { flash: { error: 'The article changed. Reload before editing.' } } });
        const confirm = vi.spyOn(window, 'confirm').mockReturnValueOnce(false).mockReturnValue(true);
        const { rerender } = render(page(live));
        expect(screen.getByRole('alert')).toHaveTextContent('The article changed');
        fireEvent.click(button('Withdraw article'));
        expect(router.post).not.toHaveBeenCalled();
        fireEvent.click(button('Withdraw article'));
        expectAction('withdraw');
        fireEvent.click(button('Turn on automatic refresh'));
        expectAction('toggle');
        fireEvent.click(button('Mark reviewed for 90 days'));
        expectAction('reviewed');
        rerender(page(draft));
        fireEvent.click(button('Discard draft'));
        expectAction('discard');
        expect(confirm).toHaveBeenCalledTimes(3);
    });
});
