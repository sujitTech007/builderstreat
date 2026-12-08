@extends('layouts.frontend')

@section('title', 'Create an Account | Builderstreat')

@section('content')
<section class="section wrap">
    <div class="section-head text-center">
        <div class="eyebrow">Join Builderstreat</div>
        <h1>Create your account</h1>
        <p>Choose Buyer or Seller to get started.</p>
    </div>

    <div class="row justify-content-center">
        <div class="col-lg-7 col-md-9">
            <div class="login-form rounded-4 p-4">
                <form id="register-form" enctype="multipart/form-data">
                    @csrf
                    <div id="register-message" class="small mb-3" role="status" aria-live="polite" style="white-space: pre-line"></div>
                    <div class="mb-3" id="registration-role-container">
                        <label for="register-role" class="form-label">Register as</label>
                        <select class="form-select" name="role" id="register-role" required>
                            <option value="">Choose account type</option>
                            <option value="buyer" @selected($selectedRole === 'buyer')>Buyer</option>
                            <option value="seller" @selected($selectedRole === 'seller')>Seller</option>
                        </select>
                    </div>
                    <div id="registration-fields" hidden>
                        <div class="mb-3">
                            <label for="register-name" class="form-label">Full name</label>
                            <input class="form-control" type="text" name="name" id="register-name" maxlength="255">
                        </div>
                        <div class="mb-3">
                            <label for="register-email" class="form-label">Email</label>
                            <input class="form-control" type="email" name="email" id="register-email" maxlength="255">
                        </div>
                        <div class="mb-3">
                            <label for="register-phone" class="form-label">Mobile number</label>
                            <div class="d-flex gap-2">
                                <select class="form-select" name="country_code" id="register-country-code" aria-label="Country code">
                                    <option value="+1">+1 Canada / United States</option>
                                    <option value="+91" selected>+91 India</option>
                                    <option value="+92">+92 Pakistan</option>
                                </select>
                                <input class="form-control" type="tel" name="phone" id="register-phone" inputmode="numeric" maxlength="13" pattern="[0-9]{7,13}" placeholder="Local number only">
                            </div>
                        </div>
                        <div class="mb-3" id="password-fields">
                            <label for="register-password" class="form-label">Password</label>
                            <input class="form-control" type="password" name="password" id="register-password" minlength="10" autocomplete="new-password">
                            <label for="register-password-confirmation" class="form-label mt-2">Confirm password</label>
                            <input class="form-control" type="password" name="password_confirmation" id="register-password-confirmation" minlength="10" autocomplete="new-password">
                            <small class="text-muted">At least 10 characters. Buyer accounts use a password and OTP to log in.</small>
                        </div>
                        <div class="mb-3" id="company-field">
                            <label for="company-name" class="form-label">Company name</label>
                            <input class="form-control" type="text" name="company_name" id="company-name" maxlength="255">
                        </div>
                        <div class="mb-3" id="document-field">
                            <label for="seller-document" class="form-label">Business document</label>
                            <input class="form-control" type="file" name="document" id="seller-document" accept=".pdf,.jpg,.jpeg,.png">
                            <small class="text-muted">PDF, JPG or PNG, up to 5 MB.</small>
                        </div>
                        <button class="btn btn-amber w-100" type="submit">Create account</button>
                    </div>
                </form>
                <div id="registration-otp" class="mt-3" hidden>
                    <label for="registration-code" class="form-label">Verification code</label>
                    <input class="form-control mb-3" type="text" id="registration-code" inputmode="numeric" maxlength="6" autocomplete="one-time-code">
                    <button class="btn btn-amber w-100" type="button" id="verify-registration">Verify phone number</button>
                </div>
                <p class="text-center mt-4 mb-0">Already registered? <a href="{{ route('login') }}">Log in</a></p>
            </div>
        </div>
    </div>
</section>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('register-form');
    const role = document.getElementById('register-role');
    const roleContainer = document.getElementById('registration-role-container');
    const fields = document.getElementById('registration-fields');
    const passwordFields = document.getElementById('password-fields');
    const companyField = document.getElementById('company-field');
    const documentField = document.getElementById('document-field');
    const message = document.getElementById('register-message');
    const otpSection = document.getElementById('registration-otp');
    let registeredUserId = null;

    function toggleRoleFields() {
        const seller = role.value === 'seller';
        const buyer = role.value === 'buyer';
        fields.hidden = !buyer && !seller;
        document.getElementById('register-name').required = buyer || seller;
        document.getElementById('register-email').required = buyer || seller;
        document.getElementById('register-phone').required = buyer || seller;
        document.getElementById('register-password').required = buyer;
        document.getElementById('register-password-confirmation').required = buyer;
        document.getElementById('company-name').required = seller;
        document.getElementById('seller-document').required = seller;
        passwordFields.hidden = seller;
        companyField.hidden = !seller;
        documentField.hidden = !seller;
    }

    async function post(url, body, isFormData) {
        const headers = {
            'Accept': 'application/json',
            'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value
        };
        if (!isFormData) headers['Content-Type'] = 'application/json';
        const response = await fetch(url, {
            method: 'POST',
            headers: headers,
            body: isFormData ? body : JSON.stringify(body)
        });
        const result = await response.json();
        if (!response.ok) {
            const fieldErrors = result.errors
                ? Object.entries(result.errors).map(([field, errors]) => field + ': ' + errors.join(' ')).join('\n')
                : '';
            throw new Error([result.message, fieldErrors].filter(Boolean).join('\n'));
        }
        return result;
    }

    role.addEventListener('change', toggleRoleFields);
    toggleRoleFields();
    document.getElementById('register-phone').addEventListener('input', function () {
        const rawPhone = this.value.trim();
        let digits = rawPhone.replace(/\D/g, '');
        const dialingCode = document.getElementById('register-country-code').value.replace(/\D/g, '');
        if (rawPhone.startsWith('+') && digits.startsWith(dialingCode)) {
            digits = digits.slice(dialingCode.length);
        }
        this.value = digits.slice(0, 13);
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        message.textContent = '';
        try {
            const result = await post(@json(route('register.store')), new FormData(form), true);
            if (result.data.verification_required) {
                registeredUserId = result.data.user_id;
                fields.hidden = true;
                otpSection.hidden = false;
                roleContainer.hidden = true;
            } else if (result.data.approval_required) {
                fields.hidden = true;
                roleContainer.hidden = true;
            }
            message.textContent = result.message;
        } catch (error) {
            message.textContent = error.message;
        }
    });

    document.getElementById('verify-registration').addEventListener('click', async function () {
        message.textContent = '';
        try {
            const result = await post(@json(route('register.verify')), {
                user_id: registeredUserId,
                otp: document.getElementById('registration-code').value
            }, false);
            window.location.assign(result.data.redirect);
        } catch (error) {
            message.textContent = error.message;
        }
    });
});
</script>
@endpush
