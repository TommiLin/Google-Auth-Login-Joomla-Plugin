(function () {
    'use strict';

    const buttonMarkup = document.currentScript.dataset.googleauthButton;
    const jreviewsSelector = '#jr-login-form form, .jrLoginForm form, .jrLoginBox form, form[name="jrLogin"]';
    const standardLoginSelector = [
        'form#login-form',
        'form.cbLoginForm',
        'form.mod-login',
        'form.login-form',
        'form.com_comprofiler',
        'form[name="login"]'
    ].join(',');

    function isJReviewsLoginForm(form) {
        if (form.matches(jreviewsSelector)) {
            return true;
        }

        // JReviews' "Account required" layout has a generic jrForm class.
        // The two hidden fields distinguish its login form from review search.
        return form.classList.contains('jrForm')
            && form.querySelector('input[name="data[controller]"][value="users"]') !== null
            && form.querySelector('input[name="data[action]"][value="login"]') !== null;
    }

    function createButton() {
        const template = document.createElement('template');
        template.innerHTML = buttonMarkup.trim();

        return template.content.firstElementChild;
    }

    function directSiblingButton(form) {
        const next = form.nextElementSibling;

        return next && next.classList.contains('google-auth-container') ? next : null;
    }

    function fitReviewLoginButton(form, button) {
        // Only the compact login form shown while adding a review needs this width.
        // Sidebar and other JReviews login buttons deliberately keep their current layout.
        if (!button || !form.closest('#jr-login-form')) {
            return;
        }

        const formWidth = Math.ceil(form.getBoundingClientRect().width);

        if (formWidth <= 0) {
            return;
        }

        button.style.flexBasis = 'auto';
        button.style.width = formWidth + 'px';
        button.style.maxWidth = '100%';
    }

    function placeJReviewsButton(form) {
        const scope = form.closest('.jrLoginBox, .jrLoginForm, #jr-login-form') || form.parentElement;

        if (!scope) {
            return;
        }

        let button = scope.querySelector('.google-auth-container') || directSiblingButton(form);

        if (!button) {
            button = createButton();
        }

        if (button && button.previousElementSibling !== form) {
            form.insertAdjacentElement('afterend', button);
        }

        fitReviewLoginButton(form, button);
    }

    function placeStandardLoginButton(form) {
        if (isJReviewsLoginForm(form)) {
            return;
        }

        let button = form.querySelector('.google-auth-container') || directSiblingButton(form);

        if (!button) {
            button = createButton();
        }

        if (!button) {
            return;
        }

        const helperLink = form.querySelector(
            'a[href*="lostpassword"], a[href*="register"]'
        );

        if (helperLink) {
            const helperBlock = helperLink.closest(
                'ul, ol, .login-links, .login-helpers, .forgot-password, .form-group, .control-group'
            );

            if (helperBlock && helperBlock !== form && helperBlock.parentNode) {
                if (button.nextElementSibling !== helperBlock) {
                    helperBlock.parentNode.insertBefore(button, helperBlock);
                }
            } else if (button.nextElementSibling !== helperLink) {
                helperLink.insertAdjacentElement('beforebegin', button);
            }

            return;
        }

        const submit = form.querySelector(
            'button[type="submit"], input[type="submit"], button:not([type])'
        );
        const submitBlock = submit && submit.closest(
            '.control-group, .form-group, .login-button, .jrLoginButton, .uk-margin'
        );

        if (submitBlock && submitBlock !== form) {
            if (submitBlock.nextElementSibling !== button) {
                submitBlock.insertAdjacentElement('afterend', button);
            }
        } else if (form.lastElementChild !== button) {
            form.append(button);
        }
    }

    function findSubmit(form) {
        return form.querySelector(
            'button[type="submit"], input[type="submit"], button:not([type])'
        );
    }

    function matchIconHeight(form, container) {
        // Icon-only mode (when enabled): make the icon button a square as tall as the form's own submit button.
        if (!container || container.getAttribute('data-match-height') !== '1') {
            return;
        }

        const link = container.querySelector('a');
        const submit = findSubmit(form);

        if (!link || !submit) {
            return;
        }

        const size = Math.round(submit.getBoundingClientRect().height);

        if (size <= 0) {
            return;
        }

        const px = size + 'px';

        if (link.style.height !== px) {
            link.style.width = px;
            link.style.height = px;
            link.style.minHeight = '0';
            link.style.padding = '0';
        }
    }

    function matchSubmitStyle(form, container) {
        // Optional mode: reuse the login form's own submit button classes so the Google button
        // looks and reacts on hover exactly like the template's button.
        if (!container || container.getAttribute('data-match-submit') !== '1') {
            return;
        }

        const link = container.querySelector('a');

        if (!link || link.getAttribute('data-submit-matched') === '1') {
            return;
        }

        const submit = findSubmit(form);

        if (!submit) {
            return;
        }

        submit.classList.forEach(function (name) {
            if (name.indexOf('webauthn') === -1) {
                link.classList.add(name);
            }
        });

        link.setAttribute('data-submit-matched', '1');
    }

    function matchAllSubmitStyles() {
        document.querySelectorAll('.google-auth-container').forEach(function (container) {
            const sibling = container.previousElementSibling;
            const form = container.closest('form')
                || (sibling && sibling.tagName === 'FORM' ? sibling : null);

            if (!form) {
                return;
            }

            matchSubmitStyle(form, container);
            matchIconHeight(form, container);
        });
    }

    function addGoogleButtons() {
        document.querySelectorAll('form').forEach(function (form) {
            if (isJReviewsLoginForm(form)) {
                placeJReviewsButton(form);
            }
        });

        const handled = new Set(document.querySelectorAll(standardLoginSelector));
        handled.forEach(placeStandardLoginButton);

        // Joomla core login forms whose id/class differ from the fixed selectors above
        // (e.g. YOOtheme/Cassiopeia render id="login-form-16" with no class or name).
        // Every one of them posts task=user.login, so detect by that hidden field.
        document.querySelectorAll('form').forEach(function (form) {
            if (handled.has(form) || isJReviewsLoginForm(form)) {
                return;
            }

            if (form.querySelector('input[name="task"][value="user.login"]') !== null) {
                placeStandardLoginButton(form);
            }
        });

        matchAllSubmitStyles();
    }

    function start() {
        addGoogleButtons();

        // Recalculate when the form becomes visible or the viewport changes.
        window.addEventListener('resize', addGoogleButtons);
        document.addEventListener('click', function () {
            window.setTimeout(addGoogleButtons, 0);
        });

        let scheduled = false;
        const observer = new MutationObserver(function () {
            if (scheduled) {
                return;
            }

            scheduled = true;
            window.setTimeout(function () {
                scheduled = false;
                addGoogleButtons();
            }, 0);
        });

        observer.observe(document.body, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();