document.addEventListener('DOMContentLoaded', function () {
    'use strict';

    function setFieldError(input, errorEl, message) {
        if (!input || !errorEl) {
            return;
        }
        errorEl.textContent = message;
        if (message !== '') {
            input.setAttribute('aria-invalid', 'true');
        } else {
            input.removeAttribute('aria-invalid');
        }
    }

    function wirePasswordToggle(buttonId, inputId) {
        var button = document.getElementById(buttonId);
        var input = document.getElementById(inputId);
        if (!button || !input) {
            return;
        }
        var toggleText = button.querySelector('.toggle-text');
        button.addEventListener('click', function () {
            var isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            button.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
            button.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
            if (toggleText) {
                toggleText.textContent = isPassword ? 'Hide' : 'Show';
            }
        });
    }

    wirePasswordToggle('toggle-password', 'password');
    wirePasswordToggle('toggle-confirm-password', 'confirm_password');

    var formError = document.getElementById('form-error');

    var loginForm = document.getElementById('login-form');
    if (loginForm) {
        var identifierInput = document.getElementById('identifier');
        var passwordInput = document.getElementById('password');
        var identifierError = document.getElementById('identifier-error');
        var passwordError = document.getElementById('password-error');

        if (identifierInput && passwordInput) {
            identifierInput.addEventListener('input', function () {
                if (identifierInput.value.trim() !== '') {
                    setFieldError(identifierInput, identifierError, '');
                }
            });

            passwordInput.addEventListener('input', function () {
                if (passwordInput.value !== '') {
                    setFieldError(passwordInput, passwordError, '');
                }
            });

            loginForm.addEventListener('submit', function (event) {
                var hasError = false;
                var firstInvalid = null;

                if (formError) {
                    formError.textContent = '';
                    formError.classList.add('is-hidden');
                }

                if (identifierInput.value.trim() === '') {
                    setFieldError(identifierInput, identifierError, 'Please enter your email, BRACU ID, or admin username.');
                    hasError = true;
                    firstInvalid = identifierInput;
                } else {
                    setFieldError(identifierInput, identifierError, '');
                }

                if (passwordInput.value === '') {
                    setFieldError(passwordInput, passwordError, 'Please enter your password.');
                    hasError = true;
                    if (!firstInvalid) {
                        firstInvalid = passwordInput;
                    }
                } else {
                    setFieldError(passwordInput, passwordError, '');
                }

                if (hasError) {
                    event.preventDefault();
                    if (firstInvalid) {
                        firstInvalid.focus();
                    }
                }
            });
        }
    }

    var registerForm = document.getElementById('register-form');
    if (registerForm) {
        var roleSelect = document.getElementById('role');
        var studentFields = document.getElementById('student-fields');
        var staffFields = document.getElementById('staff-fields');

        function syncRoleFields() {
            if (!roleSelect || !studentFields || !staffFields) {
                return;
            }
            var isStaff = roleSelect.value === 'SIC_STAFF';
            studentFields.classList.toggle('is-hidden', isStaff);
            staffFields.classList.toggle('is-hidden', !isStaff);
        }

        if (roleSelect) {
            roleSelect.addEventListener('change', syncRoleFields);
            syncRoleFields();
        }

        var requiredFields = [
            { id: 'name', errorId: 'name-error', message: 'Please enter your full name.', trim: true },
            { id: 'bracu_id', errorId: 'bracu_id-error', message: 'Please enter your BRACU ID.', trim: true },
            { id: 'email', errorId: 'email-error', message: 'Please enter your university email.', trim: true },
            { id: 'password', errorId: 'password-error', message: 'Please enter a password.', trim: false },
            { id: 'confirm_password', errorId: 'confirm_password-error', message: 'Please confirm your password.', trim: false }
        ];

        requiredFields.forEach(function (item) {
            var input = document.getElementById(item.id);
            var errorEl = document.getElementById(item.errorId);
            if (input && errorEl) {
                input.addEventListener('input', function () {
                    var val = item.trim ? input.value.trim() : input.value;
                    if (val !== '') {
                        setFieldError(input, errorEl, '');
                    }
                });
            }
        });

        registerForm.addEventListener('submit', function (event) {
            var hasError = false;
            var firstInvalid = null;

            if (formError) {
                formError.textContent = '';
                formError.classList.add('is-hidden');
            }

            requiredFields.forEach(function (item) {
                var input = document.getElementById(item.id);
                var errorEl = document.getElementById(item.errorId);
                if (!input) {
                    return;
                }
                var val = item.trim ? input.value.trim() : input.value;
                if (val === '') {
                    setFieldError(input, errorEl, item.message);
                    hasError = true;
                    if (!firstInvalid) {
                        firstInvalid = input;
                    }
                } else {
                    setFieldError(input, errorEl, '');
                }
            });

            if (hasError) {
                event.preventDefault();
                if (firstInvalid) {
                    firstInvalid.focus();
                }
            }
        });
    }
});
