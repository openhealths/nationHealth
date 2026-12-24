document.addEventListener('DOMContentLoaded', function() {
    //! Contact form elements
    const form = document.getElementById('contact-form');
    const successModal = document.getElementById('successModal');
    const closeModalButton = document.getElementById('closeModal');
    const csrfToken = document.querySelector('meta[name="csrf-token"]').getAttribute('content');
    const submitButton = form.querySelector('button[type="submit"]');
    const formError = document.getElementById('contact-form-error');

    const showFormError = function() {
        formError.textContent = form.dataset.errorMessage;
        formError.classList.remove('hidden');
    }

    //! Clear error messages when the form is submitted
    const clearErrorMessages = function(selector) {
        document.querySelectorAll(selector).forEach(element => element.remove());
    }

    //! Show error messages
    const showErrorMessages = function(errors) {
        for (let field in errors) {
            const inputElement = form.querySelector(`[name="${field}"]`);
            if (inputElement) {
                clearErrorMessages(`.error-${field}`);
                errors[field].forEach(error => {
                    if (field === '_token') {
                        showFormError();
                    } else {
                        const errorElement = document.createElement('p');
                        errorElement.textContent = error;
                        errorElement.classList.add(`error-${field}`, 'text-sm', 'text-danger', 'error-message');
                        inputElement.insertAdjacentElement('afterend', errorElement);
                    }
                });
            }
        }
    }

    //! Handle form submission
    form.addEventListener('submit', function(event) {
        event.preventDefault();

        if (submitButton.disabled) {
            return;
        }

        const formData = new FormData(form);

        clearErrorMessages('.error-message');
        formError.classList.add('hidden');
        submitButton.disabled = true;

        fetch(form.action, {
            method: 'POST',
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: formData,
        })
        .then(response => response.json())
        .then(data => {
            clearErrorMessages('.error-message');

            if (data.errors) {
                showErrorMessages(data.errors);
            }

            //* Handle successful response
            if (data.success) {
                form.reset();
                successModal.classList.remove('hidden');
            }

            if (!data.success && !data.errors) {
                showFormError();
            }
        })
        .catch(error => {
            console.error(error);
            showFormError();
        })
        .finally(() => {
            submitButton.disabled = false;
        });
    });

    //! Close modal when the close button is clicked
    closeModalButton.addEventListener('click', function() {
        successModal.classList.add('hidden');
    });
});
