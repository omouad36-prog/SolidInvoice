import './scss/app.scss';
// Browser-side developer tools are not registered in the customer application.

import { getApp, registerControllers } from '@solidworx/platform';

import PasswordStrength from './controllers/password-strength-controller';
import AccountPasswordVisibility from './controllers/account-password-visibility-controller';

// Reuse the Stimulus application the platform's `_platform_ui` entry bootstraps,
// rather than starting a second one that would register every controller twice.
export const app = getApp();

registerControllers(require.context(
    '@symfony/stimulus-bridge/lazy-controller-loader!./controllers',
    true,
    /\.[jt]sx?$/
));

app.register('password-strength', PasswordStrength);
app.register('account-password-visibility', AccountPasswordVisibility);

// Ensure mobile hamburger toggles respond reliably on iOS Safari & Chrome even
// if Bootstrap's delegated Collapse handler is bypassed or interrupted mid-transition.
const initMobileNavToggler = (): void => {
    if (document.documentElement.dataset.siMobileNavBound === '1') {
        return;
    }
    document.documentElement.dataset.siMobileNavBound = '1';

    document.addEventListener('click', (event: MouseEvent) => {
        const eventTarget = event.target;
        if (!(eventTarget instanceof Element)) {
            return;
        }

        const toggler = eventTarget.closest<HTMLButtonElement>('button.navbar-toggler[data-bs-toggle="collapse"]');
        if (!toggler) {
            return;
        }

        const selector = toggler.getAttribute('data-bs-target') || toggler.getAttribute('aria-controls');
        if (!selector) {
            return;
        }

        const targetEl = selector.startsWith('#')
            ? document.querySelector<HTMLElement>(selector)
            : document.getElementById(selector);
        if (!targetEl) {
            return;
        }

        const wasOpen = targetEl.classList.contains('show');

        // Wait one animation frame to see whether Bootstrap/Tabler Collapse already started toggling.
        window.requestAnimationFrame(() => {
            const isTransitioning = targetEl.classList.contains('collapsing');
            const isNowOpen = targetEl.classList.contains('show');
            if (isTransitioning || isNowOpen !== wasOpen) {
                return;
            }

            const nextOpen = !wasOpen;
            targetEl.classList.toggle('show', nextOpen);
            toggler.classList.toggle('collapsed', !nextOpen);
            toggler.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
        });
    });

    document.addEventListener('keydown', (event: KeyboardEvent) => {
        if (event.key !== 'Escape') {
            return;
        }
        const openMenu = document.querySelector<HTMLElement>('#sidebar-menu.show');
        if (!openMenu) {
            return;
        }
        openMenu.classList.remove('show');
        const toggler = document.querySelector<HTMLButtonElement>('button.navbar-toggler[data-bs-target="#sidebar-menu"]');
        if (toggler) {
            toggler.classList.add('collapsed');
            toggler.setAttribute('aria-expanded', 'false');
        }
    });
};

if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initMobileNavToggler, { once: true });
} else {
    initMobileNavToggler();
}

export default app
