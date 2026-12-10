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
4. Import `postman/Builderstreat Mobile API.postman_collection.json` in
   Postman. Its request URLs use
   `https://techiedom.in/builderstreat/api/v1` directly. To point the
   collection to another environment, replace that base URL in the request
   URLs and update the `base_url` collection variable.

The repository includes migrations for `order_payments` and the API support
tables, along with the user phone normalization migration. It does not contain
migrations for the website's other existing business tables, so those tables
must already exist in the configured application database.

## Authentication

- **Register:** `POST /auth/register` with a required `role` of `buyer` or
  `seller`. Buyer registration requires a password and sends an OTP. Seller
  registration requires `company_name` and `document_base64` in the JSON body;
  an administrator must approve the account before seller login.
- **Request login OTP:** `POST /auth/otp/send` with `country_code` and local
  `phone`. Buyer accounts also require `password`; Seller accounts are
  identified by phone and must already be approved. The API returns the
  detected role.
- **Resend login OTP:** `POST /auth/otp/resend` with the same phone, optional
  `role` for ambiguous legacy numbers, and Buyer `password` when applicable.
  Resends are limited to three requests per phone number every five minutes;
  a rate-limited response returns HTTP 429 and a retry delay in `errors.otp`.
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
- Registration and OTP requests do not require a bearer token. In Postman,
  authorize by verifying OTP first; the Buyer and Seller folders then use the
  saved token automatically.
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

## JSON request bodies and file uploads

Requests that carry data use `Content-Type: application/json` and raw JSON
bodies in Postman. GET requests do not send a request body. For file fields,
send the file bytes as a base64 string (plain base64 or a `data:<mime>;base64,`
data URI):

- Seller registration: `document_base64` is required; allowed files are PDF,
  JPG, or PNG, up to 5 MB after decoding.
- Buyer/seller profile updates: optional `profile_image_base64`; JPG or PNG,
  up to 2 MB after decoding.
- Seller product create/update: optional `image_base64`; JPG, PNG, GIF, WEBP,
  MP4, MOV, AVI, or WEBM, up to 20 MB after decoding.

Example:

```json
{
  "role": "seller",
  "name": "Jordan Lee",
  "email": "seller@example.com",
  "country_code": "+1",
  "phone": "5551234567",
  "company_name": "Example Building Supply",
  "document_base64": "JVBERi0xLjQK..."
}
```

Convert the full file to base64 before sending; the abbreviated value above is
illustrative only. The Postman collection uses a runnable Buyer registration
sample. To register a Seller, replace the role, add `company_name`, and provide
the complete encoded document.

## API modules

The Postman collection covers the shared API routes, organized into
Authentication, Catalog, Buyer, and Seller folders. Legacy role-specific
authentication aliases remain available for existing clients but are not
duplicated in the collection. Administrative management endpoints are
intentionally not exposed through this API.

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
   provide `company_name` and the complete base64-encoded document in
   `document_base64`, then have a website administrator approve the account
   before login.
2. Use `POST Send OTP` with the account's country code and local phone. Include
   `password` for Buyer accounts. Use `role` only if the API reports an
   ambiguous legacy phone number.
3. If the code expires or is not received, use `POST Resend OTP` with the same
    phone and applicable credentials. The API permits three resends per phone
    every five minutes.
4. Use `POST Verify OTP`; its test script saves the returned bearer token in
   the collection variable.
5. Use Catalog requests without authentication. Use buyer or seller requests
   with the corresponding account token; replace the sample resource IDs using
   the collection variables.
6. For a seller product flow, purchase/activate a plan first. Use a valid
   Stripe payment token for paid plans; a free active plan requires no Stripe
   charge. The payment endpoints use server-side plan/order amounts rather
   than client-provided amounts.
7. The collection includes JSON success and validation-error examples for
   each request. Most API reads are paginated and follow Laravel's paginator
   structure inside `data`.
