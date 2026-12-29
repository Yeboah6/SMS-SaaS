import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { installFormValidity, validityMessage } from '@/utils/form-validity';

let uninstall;

beforeEach(() => {
    uninstall = installFormValidity(document);
});

afterEach(() => {
    uninstall();
    document.body.innerHTML = '';
});

/** Builds a form from HTML and asks the browser to check it, as pressing its submit button does. */
function check(html) {
    document.body.innerHTML = `<form>${html}<button type="submit">Save</button></form>`;
    const form = document.querySelector('form');
    const passed = form.reportValidity();

    return { form, passed };
}

const messages = () => Array.from(document.querySelectorAll('[data-client-error]')).map((node) => node.textContent);

describe('the browser checks of a form', () => {
    it('shows a message naming the empty field under it instead of a pop-up, and blocks the form', () => {
        const { passed } = check(`
            <div class="space-y-2"><label for="first">First name</label><input id="first" required><p>Hint</p></div>
            <div class="space-y-2"><label for="email">Email (optional)</label><input id="email" type="email" value="kofi"></div>`);

        const first = document.getElementById('first');

        expect(passed).toBe(false);
        expect(messages()).toEqual(['The first name field is required.', 'The email field must be a valid email address.']);
        // Right under the field, before its hint, marked as an error and linked to the field for screen readers.
        expect(first.nextElementSibling).toHaveTextContent('The first name field is required.');
        expect(first.nextElementSibling).toHaveClass('input-error', 'text-destructive');
        expect(first).toHaveAttribute('aria-invalid', 'true');
        expect(first.getAttribute('aria-describedby')).toBe(first.nextElementSibling.id);
        // The first field with a problem gets the focus.
        expect(document.activeElement).toBe(first);
    });

    it('cancels the browser pop-up for every field', () => {
        let bubbles = 0;
        const count = (event) => {
            if (!event.defaultPrevented) bubbles += 1;
        };
        // `invalid` does not bubble: listeners on the document see it while it is captured, in the order they were added.
        document.addEventListener('invalid', count, true);

        check(
            '<label for="c">Class</label><select id="c" required><option value="">Choose</option></select><label for="t">Term</label><input id="t" required>',
        );
        document.removeEventListener('invalid', count, true);

        expect(messages()).toEqual(['The class field is required.', 'The term field is required.']);
        expect(bubbles).toBe(0);
    });

    it('removes the message when the field is edited, and shows it again on the next try if still wrong', () => {
        const { form } = check('<label for="name">Name</label><input id="name" required>');
        const input = document.getElementById('name');

        input.value = 'Ama';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(messages()).toEqual([]);
        expect(input).not.toHaveAttribute('aria-invalid');
        expect(input).not.toHaveAttribute('aria-describedby');

        input.value = '';
        form.reportValidity();
        form.reportValidity();
        expect(messages()).toEqual(['The name field is required.']);
    });

    it('keeps a server error marking that was already on the field', () => {
        check('<label for="code">Code</label><input id="code" required aria-invalid="true" aria-describedby="hint">');
        const input = document.getElementById('code');

        expect(input.getAttribute('aria-describedby')).toMatch(/^hint client-error-\d+$/);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(input).toHaveAttribute('aria-invalid', 'true');
        expect(input).toHaveAttribute('aria-describedby', 'hint');
    });

    it('puts the message after a wrapper around the field (show-password button), not inside it', () => {
        check(`<div><label for="password">Password</label>
            <div class="relative"><input id="password" type="password" required><button type="button">Show</button></div></div>`);

        const wrapper = document.querySelector('.relative');

        expect(wrapper.nextElementSibling).toHaveTextContent('The password field is required.');
        expect(wrapper.querySelector('[data-client-error]')).toBeNull();
    });

    it('gives the message a row of its own in a grid', () => {
        check('<div style="display: grid"><input aria-label="Score" type="number" min="0" value="-1"><input aria-label="Remark"></div>');

        const message = document.querySelector('[data-client-error]');

        expect(message).toHaveTextContent('The Score field must be at least 0.');
        expect(message.style.gridColumn).toBe('1 / -1');
    });

    it('shows one message for a required group of radio buttons, cleared by choosing one', () => {
        check(`<fieldset><legend>Gender</legend>
            <label><input type="radio" name="gender" value="female" required> Female</label>
            <label><input type="radio" name="gender" value="male"> Male</label></fieldset>`);

        expect(messages()).toEqual(['The gender field is required.']);
        expect(document.querySelector('fieldset').lastElementChild).toHaveTextContent('The gender field is required.');

        const male = document.querySelector('input[value="male"]');
        male.checked = true;
        male.dispatchEvent(new Event('change', { bubbles: true }));
        expect(messages()).toEqual([]);
    });

    it('asks for a required tick box to be accepted', () => {
        check('<label><input type="checkbox" required> I accept the terms</label>');

        expect(messages()).toEqual(['The I accept the terms field must be accepted.']);
    });

    it('clears the messages of a form that is being sent', () => {
        const { form } = check('<label for="name">Name</label><input id="name" required>');

        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        expect(messages()).toEqual([]);
    });

    it('stops when uninstalled: the browser reports the checks itself again', () => {
        uninstall();
        uninstall = () => undefined;

        let cancelled = null;
        document.addEventListener('invalid', (event) => (cancelled = event.defaultPrevented), { capture: true, once: true });
        check('<label for="name">Name</label><input id="name" required>');

        expect(messages()).toEqual([]);
        expect(cancelled).toBe(false);
    });
});

describe('messages for each kind of check', () => {
    const field = (html) => {
        document.body.innerHTML = `<label for="f">Amount paid</label>${html}`;
        return document.getElementById('f');
    };

    it('names the field in words like the server does', () => {
        expect(validityMessage(field('<input id="f" required>'))).toBe('The amount paid field is required.');
        expect(validityMessage(field('<input id="f" type="url" value="example">'))).toBe(
            'The amount paid field must be a valid URL, starting with https://.',
        );
        expect(validityMessage(field('<input id="f" pattern="[0-9]+" value="abc" title="Digits only.">'))).toBe(
            'The amount paid field format is invalid. Digits only.',
        );
        expect(validityMessage(field('<input id="f" type="number" max="10" value="12">'))).toBe(
            'The amount paid field must not be greater than 10.',
        );
        // jsdom does not check `step`: the browser's result is given here.
        const stepped = (step) => {
            const input = field(`<input id="f" type="number" step="${step}">`);
            Object.defineProperty(input, 'validity', { value: { stepMismatch: true } });
            return validityMessage(input);
        };
        expect(stepped('1')).toBe('The amount paid field must be a whole number.');
        expect(stepped('0.01')).toBe('The amount paid field must be a multiple of 0.01.');
        expect(validityMessage(field('<input id="f" type="date" min="2026-01-01" value="2025-12-31">'))).toBe(
            'The amount paid field must be on or after 1 Jan 2026.',
        );
    });

    it('keeps capitals the label needs, and uses a message the page set itself', () => {
        document.body.innerHTML = '<label for="s">SMS sender ID</label><input id="s" required>';
        expect(validityMessage(document.getElementById('s'))).toBe('The SMS sender ID field is required.');

        const custom = field('<input id="f">');
        custom.setCustomValidity('Choose a different code.');
        expect(validityMessage(custom)).toBe('Choose a different code.');
    });

    it('says "This field" only when nothing names the field', () => {
        document.body.innerHTML = '<input id="x" required>';
        expect(validityMessage(document.getElementById('x'))).toBe('This field is required.');
    });
});
