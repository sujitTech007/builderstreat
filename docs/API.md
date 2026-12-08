# Builderstreat Mobile API

The API is versioned under `/api/v1` and returns JSON using this envelope:

```json
{
  "status": true,
  "message": "Data retrieved successfully.",
  "data": {}
}
```

Validation errors return HTTP 422 with `status: false`, a readable `message`,
and field-specific `errors`. Authentication failures return 401, authorization
failures return 403, missing resources return 404, and database/server failures
return a non-empty error message without exposing internal exception details.

## Setup

1. Point the application at the existing Builderstreat database and make sure
   its existing business tables (`users`, `products`, `categories`,
   `inquiries`, `orders`, `subscriptions`, and related tables) are present.
2. Set `STRIPE_SECRET`, `TWILIO_ACCOUNT_SID`, `TWILIO_AUTH_TOKEN`, and
   `TWILIO_VERIFY_SID` in the environment when using Stripe payments and
   production phone verification.
3. Run `php artisan migrate` to create the `mobile_api_tokens` table and the
   `cache`/`cache_locks` tables required by the configured database cache
   store (including API request throttling), and normalize legacy user phone
   numbers to local digits in `phone` while keeping the prefix in
   `country_code`. Back up the existing database
   before applying migrations in a deployed environment.
4. Start the Laravel app, then import
   `postman/Builderstreat Mobile API.postman_collection.json` in Postman.
   The collection's `base_url` defaults to
   `http://localhost/builderstreat/api/v1` for the XAMPP setup; change it if
   the app runs elsewhere. For `php artisan serve`, use
   `http://127.0.0.1:8000/api/v1`.

The repository includes migrations for `order_payments` and the API support
tables, along with the user phone normalization migration. It does not contain
migrations for the website's other existing business tables, so those tables
must already exist in the configured application database.

## Authentication

- **Register:** `POST /auth/register` with a required `role` of `buyer` or
  `seller`. Buyer registration requires a password and sends an OTP. Seller
  registration requires `company_name` and a `document` upload; an
  administrator must approve the account before seller login.
- **Request login OTP:** `POST /auth/otp/send` with `country_code` and local
  `phone`. Buyer accounts also require `password`; Seller accounts are
  identified by phone and must already be approved. The API returns the
  detected role.
- **Verify login OTP:** `POST /auth/otp/verify` with `country_code`, `phone`,
  and `otp`. The API detects the account role and returns a bearer token. If
  legacy records make the phone ambiguous, retry either OTP request with
  `"role": "buyer"` or `"role": "seller"`.
- Legacy role-specific routes (`/auth/register/{role}`,
  `/auth/{role}/otp/send`, and `/auth/{role}/otp/verify`) remain available for
  existing clients; new integrations should use the shared routes above.
- On successful OTP verification, Postman saves the returned bearer token in
  the collection variable `token`. Protected requests send it
  as `Authorization: Bearer {{token}}`. `POST /auth/logout` revokes the current
  token; `GET /auth/me` returns the authenticated profile.
- In local/development environments, the existing OTP workflow's test code is
  `1234`. Production uses Twilio Verify and must have the service credentials
  configured.
- The database stores `country_code` (for example `+91`) separately from
  `phone` (7-13 local digits). The country code is combined with the local
  number only when sending or verifying an OTP.
- Buyer/seller registration can still complete when the confirmation email
  transport is unavailable; the response includes
  `data.email_notification_sent: false` so the client can show that email
  delivery needs attention.

Tokens are random bearer secrets stored only as SHA-256 hashes in
`mobile_api_tokens`. They expire after 30 days and can be individually revoked
by logging out.

## API modules

The Postman collection includes every registered API route, organized into
Authentication, Catalog, Buyer, and Seller folders. Administrative
management endpoints are intentionally not exposed through this API.

- **Catalog:** home data, categories, active product search/details, active
  subscription plans, and public contact-message submission.
- **Buyer:** dashboard, profile/address/bank details, categories, inquiries,
  inquiry delivery address, wishlist and its count/status, orders, payment
  history, notifications, chat, and order payments.
- **Seller:** dashboard, profile/address/bank details, products, inquiries,
  inquiry approval/status, order/payment/subscription history, subscriptions,
  notifications, and inquiry chat.
Buyer and seller endpoints require a token for the matching role. Seller
product create/read/update/delete endpoints also require an active
subscription, matching the website's subscription gate. Seller approval
remains an existing website-admin workflow. Product, inquiry, notification,
order, and payment actions are scoped to the current account where applicable.

## Postman testing workflow

1. Use `POST Register` and set `role` to `buyer` or `seller`. For Seller,
   select a local file in `document` and have a website administrator approve
   the account before login.
2. Use `POST Send OTP` with the account's country code and local phone. Include
   `password` for Buyer accounts. Use `role` only if the API reports an
   ambiguous legacy phone number.
3. Use `POST Verify OTP`; its test script saves the returned bearer token in
   the collection variable.
4. Use Catalog requests without authentication. Use buyer or seller requests
   with the corresponding account token; replace the sample resource IDs using
   the collection variables.
5. For a seller product flow, purchase/activate a plan first. Use a valid
   Stripe payment token for paid plans; a free active plan requires no Stripe
   charge. The payment endpoints use server-side plan/order amounts rather
   than client-provided amounts.
6. The collection includes JSON success and validation-error examples for
   each request. Most API reads are paginated and follow Laravel's paginator
   structure inside `data`.
