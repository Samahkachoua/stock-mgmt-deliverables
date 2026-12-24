/*
 * Keeps what the user typed while a Livewire request was on its way.
 *
 * When the server changes anything inside a property, Livewire 3 replaces the
 * whole property with the server's copy (Component.mergeNewSnapshot sets
 * reactive[rootKey]). On the lines grid that drops keystrokes: the user types
 * "5", the debounced update goes out, the server appends the next blank row,
 * the user types "0" meanwhile, and the answer puts back lines.*.qty = "5".
 *
 * So: the field that has the focus when the answer arrives keeps the user's
 * value, unless the server itself changed that field (a serial count, a
 * cleared duplicate row...). The kept value is sent again at once.
 */
const TYPED = ['text', 'search', 'number', 'email', 'tel', 'url', 'password', 'date', 'time', 'datetime-local'];

const modelOf = (el) => {
    if (!(el instanceof HTMLTextAreaElement) && !(el instanceof HTMLInputElement && TYPED.includes(el.type))) {
        return null;
    }

    const attribute = [...el.attributes].find((a) => a.name === 'wire:model' || a.name.startsWith('wire:model.'));

    return attribute ? attribute.value : null;
};

const valueAt = (data, path) => path.split('.').reduce((value, key) => (value == null ? undefined : value[key]), data);

const text = (value) => (value == null ? '' : String(value));

document.addEventListener('livewire:init', () => {
    window.Livewire.hook('commit', ({ component, respond, succeed }) => {
        const focused = () => {
            const el = document.activeElement;

            return el && el.closest('[wire\\:id]') === component.el ? el : null;
        };

        // The request is built now: the focused field's value is what it sends.
        const el = focused();
        const path = el ? modelOf(el) : null;

        if (!path) {
            return;
        }

        const sent = el.value;
        let typed = null;

        // Just before the answer is merged: what the user has typed since.
        respond(() => {
            typed = focused() === el ? el.value : null;
        });

        succeed(() => {
            if (typed === null || typed === sent) {
                return;
            }

            const now = text(valueAt(component.reactive, path));

            // The server changed the field itself: its value wins.
            if (now !== text(sent) || now === typed) {
                return;
            }

            component.$wire.$set(path, typed);
        });
    });
});
