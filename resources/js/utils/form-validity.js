/**
 * The browser's own form checks (a required field left empty, an email address without "@", a number below `min`…)
 * are shown the way server validation errors are: a message under the field that names it, and the field outlined in
 * red with a warning sign (styles in app.css). The browser's pop-up bubble ("Please fill out this field.") is never
 * shown.
 *
 * The form is still blocked by the browser until every field passes, and the server still validates everything: this
 * only changes how the browser's checks are reported. Install once, before the app starts.
 */

import { formatDate } from '@/utils/format';

const MESSAGE_CLASS = 'input-error text-xs text-destructive';
const shown = new WeakMap();
let counter = 0;

/** The field's name for a message: its label, aria-label, group legend or placeholder. */
export function fieldName(element) {
    // A radio button's own label is one of the choices ("Female"); the group's legend names the field ("Gender").
    const inGroup = (element.type === 'radio' || element.type === 'checkbox') && element.closest('fieldset')?.querySelector('legend');
    const label = inGroup || element.labels?.[0];
    const text = (value) =>
        (value ?? '')
            .replace(/\(optional\)/gi, '')
            .replace(/[*:]+\s*$/, '')
            .replace(/\s+/g, ' ')
            .trim();

    if (label && text(label.textContent)) {
        const name = text(label.textContent);

        // "First name" reads "The first name field"; "SMS sender ID" keeps its capitals.
        return /^[A-Z][a-z]/.test(name) ? name.charAt(0).toLowerCase() + name.slice(1) : name;
    }

    const labelledBy = element.getAttribute('aria-labelledby');
    const sources = [
        element.getAttribute('aria-label'),
        labelledBy && element.ownerDocument.getElementById(labelledBy)?.textContent,
        element.closest('fieldset')?.querySelector('legend')?.textContent,
        element.getAttribute('placeholder'),
    ];

    return sources.map(text).find(Boolean) ?? null;
}

/** A date limit as the app shows dates ("1 Sept 2026"); times and other values as given. */
function limit(element, value) {
    return element.type === 'date' && /^\d{4}-\d{2}-\d{2}$/.test(value) ? formatDate(`${value}T00:00:00`) : value;
}

/** A message for the browser's check that failed, worded like the server's messages. */
export function validityMessage(element) {
    const validity = element.validity;
    const name = fieldName(element);
    const field = name ? `The ${name} field` : 'This field';
    const type = element.type;
    const isDate = ['date', 'datetime-local', 'month', 'week', 'time'].includes(type);

    if (validity.valueMissing) {
        return type === 'checkbox' && !element.closest('fieldset') ? `${field} must be accepted.` : `${field} is required.`;
    }
    if (validity.typeMismatch) {
        if (type === 'email') return `${field} must be a valid email address.`;
        if (type === 'url') return `${field} must be a valid URL, starting with https://.`;
    }
    if (validity.badInput) {
        return isDate ? `${field} must be a valid date.` : `${field} must be a number.`;
    }
    if (validity.patternMismatch) {
        return `${field} format is invalid.${element.title ? ` ${element.title}` : ''}`;
    }
    if (validity.tooShort) {
        return `${field} must be at least ${element.minLength} characters.`;
    }
    if (validity.tooLong) {
        return `${field} must not be greater than ${element.maxLength} characters.`;
    }
    if (validity.rangeUnderflow) {
        return isDate ? `${field} must be on or after ${limit(element, element.min)}.` : `${field} must be at least ${element.min}.`;
    }
    if (validity.rangeOverflow) {
        return isDate
            ? `${field} must be on or before ${limit(element, element.max)}.`
            : `${field} must not be greater than ${element.max}.`;
    }
    if (validity.stepMismatch) {
        return Number(element.step) === 1 ? `${field} must be a whole number.` : `${field} must be a multiple of ${element.step}.`;
    }
    if (validity.customError && element.validationMessage) {
        return element.validationMessage;
    }

    return `${field} is not valid.`;
}

/**
 * Where the message goes: right after the part of the field group that holds the control (after a password field's
 * show/hide wrapper, not inside it), inside a checkbox group, or right after a control that has no label.
 */
function placeAfter(element) {
    if (element.type === 'checkbox' || element.type === 'radio') {
        const group = element.closest('fieldset');
        if (group) return { parent: group, after: null };

        const wrapping = element.closest('label');
        if (wrapping) return { parent: wrapping.parentElement, after: wrapping };
    }

    const label = element.labels?.[0];
    let group = label ? element.parentElement : null;

    while (group && !group.contains(label)) {
        group = group.parentElement;
    }

    if (!group) return { parent: element.parentElement, after: element };

    let node = element;
    while (node.parentElement && node.parentElement !== group) {
        node = node.parentElement;
    }

    return { parent: group, after: node };
}

function clear(element) {
    const state = shown.get(element);
    if (!state) return;

    state.node.remove();
    if (state.describedBy === null) element.removeAttribute('aria-describedby');
    else element.setAttribute('aria-describedby', state.describedBy);
    if (state.ownsInvalid && element.getAttribute('aria-invalid') === 'true') element.removeAttribute('aria-invalid');
    element.removeAttribute('data-client-invalid');
    shown.delete(element);
}

function show(element, message) {
    clear(element);

    const doc = element.ownerDocument;
    const node = doc.createElement('p');
    node.className = MESSAGE_CLASS;
    node.id = `client-error-${++counter}`;
    node.dataset.clientError = '';
    node.textContent = message;

    const { parent, after } = placeAfter(element);
    if (!parent) return;
    if (after) after.after(node);
    else parent.append(node);

    // Inside a grid the message takes a row of its own instead of the next cell.
    if (doc.defaultView?.getComputedStyle(parent).display.includes('grid')) node.style.gridColumn = '1 / -1';

    const describedBy = element.getAttribute('aria-describedby');
    const ownsInvalid = element.getAttribute('aria-invalid') !== 'true';
    element.setAttribute('aria-describedby', describedBy ? `${describedBy} ${node.id}` : node.id);
    element.setAttribute('aria-invalid', 'true');
    element.setAttribute('data-client-invalid', '');
    shown.set(element, { node, describedBy, ownsInvalid });
}

/** The other radio buttons of the same group (same form and name). */
function radioGroup(element, doc) {
    return Array.from((element.form ?? doc).querySelectorAll('input[type="radio"]')).filter((radio) => radio.name === element.name);
}

/** Removes every message of this kind inside `root` (a form, or the whole document). */
export function clearFormValidity(root) {
    root.querySelectorAll('[data-client-invalid]').forEach(clear);
}

/**
 * Installs the handlers on `doc`. Returns a function that removes them.
 */
export function installFormValidity(doc = document) {
    let firstInPass = null;

    const onInvalid = (event) => {
        const element = event.target;
        if (!(element instanceof doc.defaultView.HTMLElement) || !('validity' in element)) return;

        // No pop-up bubble: the message goes under the field instead.
        event.preventDefault();

        // The browser checks every field of the form in one go. On the first one, clear the form's earlier messages
        // (fields that were fixed since), then move to that field.
        if (firstInPass === null) {
            firstInPass = element;
            clearFormValidity(element.form ?? doc);
            setTimeout(() => {
                firstInPass = null;
            }, 0);
            element.focus({ preventScroll: true });
            element.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
        }

        // A required radio group is checked once per button: one message for the group.
        if (element.type === 'radio' && element.name && radioGroup(element, doc).some((radio) => shown.has(radio))) return;

        show(element, validityMessage(element));
    };

    // Editing a field removes its message; the browser checks it again on the next submit.
    const onEdit = (event) => {
        const element = event.target;

        if (element?.type === 'radio' && element.name) radioGroup(element, doc).forEach(clear);
        else if (shown.has(element)) clear(element);
    };

    // A form that is being sent has passed the browser's checks.
    const onSubmit = (event) => clearFormValidity(event.target);

    doc.addEventListener('invalid', onInvalid, true);
    doc.addEventListener('input', onEdit, true);
    doc.addEventListener('change', onEdit, true);
    doc.addEventListener('submit', onSubmit, true);

    return () => {
        doc.removeEventListener('invalid', onInvalid, true);
        doc.removeEventListener('input', onEdit, true);
        doc.removeEventListener('change', onEdit, true);
        doc.removeEventListener('submit', onSubmit, true);
    };
}
