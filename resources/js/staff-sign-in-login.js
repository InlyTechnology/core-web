// On the CP's login page: a browser that has signed in as Inly staff before
// gets a "Sign in with Core Cloud" button, and an address at one of the staff
// domains turns the form into "Continue with Core Cloud". Statamic renders the
// page in Vue, so this waits for the form and only adds to it.
(() => {
    const config = window.CoreWebStaffSignIn;

    if (!config) {
        return;
    }

    const known = () => document.cookie.split('; ').some((pair) => pair.startsWith(config.cookie + '='));

    const isStaff = (value) => {
        const address = value.trim().toLowerCase();

        return config.domains.some((domain) => address.endsWith('@' + domain.toLowerCase()));
    };

    // The form's own rows (fields, checkbox, button), found from their inputs so no Statamic class is relied on.
    const rowOf = (form, element) => {
        let row = element;

        while (row && row.parentElement !== form) {
            row = row.parentElement;
        }

        return row;
    };

    const enhance = () => {
        if (!window.location.pathname.endsWith(config.login)) {
            return;
        }

        const email = document.querySelector('form input[name="email"]');

        if (!email || email.dataset.coreWebStaff) {
            return;
        }

        email.dataset.coreWebStaff = '1';

        const form = email.closest('form');
        const submit = form.querySelector('button[type="submit"]');
        const emailRow = rowOf(form, email);
        const link = document.createElement('a');

        link.href = config.url;
        link.className = submit ? submit.className : '';
        link.style.justifyContent = 'center';
        emailRow.after(link);

        const update = () => {
            const staff = isStaff(email.value);

            link.textContent = staff ? config.continue : config.signIn;
            link.style.display = staff || known() ? '' : 'none';

            for (const row of form.children) {
                if (row !== emailRow && row !== link) {
                    row.style.display = staff ? 'none' : '';
                }
            }

            // Outside the form, placed beside the password field, which no longer renders.
            const forgot = document.querySelector('a[href$="' + config.forgot + '"]');

            if (forgot) {
                forgot.style.display = staff ? 'none' : '';
            }
        };

        email.addEventListener('input', update);
        // Enter in the address field: a form whose submit button is not rendered may not submit at all.
        email.addEventListener('keydown', (event) => {
            if (event.key === 'Enter' && !event.isComposing && isStaff(email.value)) {
                event.preventDefault();
                window.location.assign(config.url);
            }
        });
        // Any other submit with a staff address would post the form with no password.
        form.addEventListener('submit', (event) => {
            if (isStaff(email.value)) {
                event.preventDefault();
                event.stopImmediatePropagation();
                window.location.assign(config.url);
            }
        }, { capture: true });

        update();
    };

    new MutationObserver(enhance).observe(document.documentElement, { childList: true, subtree: true });
    enhance();
})();
