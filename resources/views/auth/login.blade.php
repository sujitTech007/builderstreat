@extends('layouts.frontend')

@section('title', 'Log In | Builderstreat')

@section('content')
<section class="section wrap">
    <div class="section-head text-center">
        <div class="eyebrow">Log In</div>
        <h1>Welcome back</h1>
        <p>Enter your phone number to identify your Buyer or Seller account.</p>
    </div>

    <div class="row justify-content-center">
        <div class="col-lg-6 col-md-8">
            <div class="login-form rounded-4 p-4">
                <form id="login-form">
                    @csrf
                    <div class="mb-3">
                        <label for="country-code" class="form-label">Country code</label>
                        <select class="form-select" name="country_code" id="country-code" required>
                            <option value="+1">+1 Canada / United States</option>
                            <option value="+91" selected>+91 India</option>
                            <option value="+92">+92 Pakistan</option>
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="phone" class="form-label">Mobile number</label>
                        <input class="form-control" type="tel" name="phone" id="phone" inputmode="numeric" maxlength="13" pattern="[0-9]{7,13}" required>
                    </div>
                    <div class="mb-3">
                        <label for="password" class="form-label">Password <span class="text-muted">(Buyer accounts)</span></label>
                        <input class="form-control" type="password" name="password" id="password" autocomplete="current-password">
                    </div>
                    <div class="mb-3" id="role-container" hidden>
                        <label for="role" class="form-label">Choose account type</label>
                        <select class="form-select" name="role" id="role">
                            <option value="">Select Buyer or Seller</option>
                            <option value="buyer">Buyer</option>
                            <option value="seller">Seller</option>
                        </select>
                    </div>
                    <button class="btn btn-ghost mb-3" type="button" id="send-otp">Send verification code</button>
                    <div class="small mb-3" id="login-message" role="status" aria-live="polite" style="white-space: pre-line"></div>
                    <div class="mb-3" id="otp-container" hidden>
                        <label for="otp" class="form-label">Verification code</label>
                        <input class="form-control" type="text" name="otp" id="otp" inputmode="numeric" maxlength="6" autocomplete="one-time-code">
                    </div>
                    <button class="btn btn-amber w-100" type="submit" id="verify-otp" hidden>Verify and log in</button>
                </form>
                <p class="text-center mt-4 mb-0">New to Builderstreat? <a href="{{ route('register') }}">Create an account</a></p>
            </div>
        </div>
    </div>
</section>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const form = document.getElementById('login-form');
    const sendButton = document.getElementById('send-otp');
    const message = document.getElementById('login-message');
    const roleContainer = document.getElementById('role-container');
    const role = document.getElementById('role');
    const otpContainer = document.getElementById('otp-container');
    const verifyButton = document.getElementById('verify-otp');

    function payload() {
        return {
            country_code: form.elements.country_code.value,
            phone: form.elements.phone.value,
            role: role.value || undefined
        };
    }

    async function send(url, body) {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value
            },
            body: JSON.stringify(body)
        });
        const result = await response.json();
        if (!response.ok) {
            if (result.data && result.data.role_required) {
                roleContainer.hidden = false;
                role.required = true;
            }
            const fieldErrors = result.errors
                ? Object.entries(result.errors).map(([field, errors]) => field + ': ' + errors.join(' ')).join('\n')
                : '';
            throw new Error([result.message, fieldErrors].filter(Boolean).join('\n'));
        }
        return result;
    }

    sendButton.addEventListener('click', async function () {
        message.textContent = '';
        try {
            const result = await send(@json(route('login.otp.send')), {
                ...payload(),
                password: form.elements.password.value
            });
            role.value = result.data.role;
            roleContainer.hidden = true;
            role.required = false;
            otpContainer.hidden = false;
            verifyButton.hidden = false;
            message.textContent = result.message;
        } catch (error) {
            message.textContent = error.message;
        }
    });

    form.addEventListener('submit', async function (event) {
        event.preventDefault();
        message.textContent = '';
        try {
            const result = await send(@json(route('login.otp.verify')), {
                ...payload(),
                otp: form.elements.otp.value
            });
            window.location.assign(result.data.redirect);
        } catch (error) {
            message.textContent = error.message;
        }
    });

    form.elements.phone.addEventListener('input', function () {
        const rawPhone = this.value.trim();
        let digits = rawPhone.replace(/\D/g, '');
        const dialingCode = form.elements.country_code.value.replace(/\D/g, '');
        if (rawPhone.startsWith('+') && digits.startsWith(dialingCode)) {
            digits = digits.slice(dialingCode.length);
        }
        this.value = digits.slice(0, 13);
    });
});
</script>
@endpush
