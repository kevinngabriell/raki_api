# RAKI API Documentation

**Version:** 1.3.0  
**Base URL:** `https://your-domain.com`  
**Timezone:** All timestamps are in `Asia/Jakarta` (WIB, UTC+7)

> **Format respons yang berlaku (A1-019).** Semua endpoint membalas satu envelope:
>
> ```json
> { "success": true,  "message": "…", "data": …, "meta": { "pagination": { … } } | null   // list endpoints; data.pagination is still sent too (deprecated), "error": null }
> { "success": false, "message": "…", "data": null, "meta": null,
>   "error": { "code": "ERR_…", "message": "…", "http_status": 4xx, "details": { … }, "field": "…" | null, "request_id": "…" } }
> ```
>
> **`error.field` (D2-031):** the request field a validation or conflict error is about (`"username"`, `"phone_number"`, `"email"`, `"first_name"`, `"language"`, `"current_password"`, `"phone_otp"`, `"new_password"`, `"company_code"`, ...), or `null`. Clients show the message under that input instead of matching the Indonesian text. `error.code` and `error.message` are unchanged; the specific reason, where there is one, is in `details.reason` (for example `taken`, `wrong_password`, `too_soon`).
>
> Seluruh contoh respons di dokumen ini memakai envelope tersebut, termasuk skrip cron `notification/*` (mode HTTP; mode CLI hanya mencetak log teks). Daftar kode di `core/ErrorCode.php`.
> Daftar kode error ada di `core/ErrorCode.php`; `request_id` sama dengan header `X-Request-ID` dan baris `movira_core.log_request`.
> Token login/refresh (`aud: raki-access`) berlaku 8 jam; respons berisi `Cache-Control: no-store`. `wa_status` hanya berisi `"sent"`
> (hasil mentah gateway tidak pernah dikirim ke klien). Untuk rincian per endpoint, rujuk koleksi Postman di folder ini.

---

## Table of Contents

1. [Authentication](#authentication)
2. [Account](#account)
3. [Menu](#menu)
4. [Session](#session)
5. [POS Transaction](#pos-transaction)
6. [Transaction](#transaction)
7. [Dashboard](#dashboard)
8. [Reward](#reward)
9. [Voucher](#voucher)
10. [Promo](#promo)
11. [Member](#member)
12. [Bonus Schema](#bonus-schema)
13. [Driver (Abang)](#driver-abang)
14. [Supply](#supply)
15. [Settings](#settings)
16. [Notification](#notification)
17. [Endpoint Tambahan](#endpoint-tambahan)
18. [Error Responses](#error-responses)

---

## Authentication

All protected endpoints require a Bearer JWT token in the `Authorization` header.

```
Authorization: Bearer <token>
```

**JWT Claims:**

| Claim | Type | Description |
|-------|------|-------------|
| `iat` | int | Issued at (Unix timestamp) |
| `exp` | int | Expiration (Unix timestamp) |
| `username` | string | User's username |
| `company_id` | string | Associated company ID |
| `role` | string | User role (`app_role_id`) |

**Token Expiry:**
- Login token: 8 hours
- OTP token: 30 days

---

## Account

### POST /account/login.php

Authenticate a user with username and password.

**Auth:** None

**Request Body:**

```json
{
  "username": "driver001",
  "password": "secret123"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `username` | string | Yes | User's username |
| `password` | string | Yes | User's password |

**Response 200:**

```json
{
  "success": true,
  "message": "Login successful",
  "data": {
    "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
    "expires_in": 1750815600,
    "user": {
      "iat": 1750786800,
      "exp": 1750815600,
      "username": "driver001",
      "company_id": "company6abc123",
      "role": "driver"
    }
  },
  "meta": null,
  "error": null
}
```

**Response 403** (correct password, account not approved; `PUT /account/otp.php` returns the same):

| account_status | message |
|----------------|----------------|
| `pending` | `Akun kamu masih menunggu persetujuan admin.` |
| `rejected` | `Pendaftaran akun kamu ditolak. Hubungi admin RAKI.` |

Any other value, including `NULL` (accounts created before self-registration), logs in as before.

---

### POST /account/register.php

Self-registration. The account is created **pending**, with no role and no company, and can't log in until an Owner approves it ([`/account/pending.php`](#get--patch-accountpendingphp)).

**Auth:** None

**Request Body:**

```json
{
  "username": "adi.raki",
  "password": "rahasia123",
  "full_name": "Adi Pratama",
  "phone_number": "6281234567890",
  "email": "adi@email.com",
  "app_id": "06660e87-37e7-491b-92c3-c772130eb57c"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `username` | string | Yes | `^[a-z0-9.]+$`, max 50. Unique |
| `password` | string | Yes | At least 8 characters |
| `full_name` | string | Yes | Trimmed, max 100. Stored in `app_user.first_name` |
| `phone_number` | string | Yes | Normalized to `62…` (`0812…` / `+62 812…` accepted), 10–15 digits. Unique within RAKI (it's the OTP / password-reset number) |
| `email` | string | Yes | Valid email, max 100 |
| `app_id` | string | No | Must be RAKI's app_id (the default) |
| `account_type` | string | No | `mitra` (default) or `abang`. See [`docs/COMPANY_CODE.md`](COMPANY_CODE.md) |
| `company_code` | string | Only for `abang` | Company code from the outlet (spaces and dashes ignored). Account waits for that outlet's owner |
| `app_role_id` | — | — | **Ignored.** The role is granted on approval |

**Responses:**

| HTTP | message |
|------|----------------|
| 201 | `Pendaftaran berhasil, menunggu persetujuan admin` · `data: { "username": "adi.raki", "account_status": "pending" }` |
| 422 | Validation message in Indonesian, safe to show as-is (e.g. `Password minimal 8 karakter.`) |
| 409 | `Username sudah dipakai` or `Nomor HP sudah terdaftar` |

---

### GET / PATCH /account/pending.php

Owner review of self-registered accounts.

**Auth:** Bearer Token, **Owner** (all sign-ups) or **Mitra/Franchise** (driver sign-ups of its own outlet only; 403 otherwise). See [`docs/COMPANY_CODE.md`](COMPANY_CODE.md).

**GET** `?page=1&limit=20` lists pending sign-ups, oldest first:

```json
{
  "success": true,
  "message": "Success",
  "data": {
    "users": [
      { "user_id": "user6abc", "username": "adi.raki", "full_name": "Adi Pratama", "phone_number": "6281234567890", "email": "adi@email.com", "created_at": "2026-09-24 09:12:00" }
    ],
    "pagination": { "total": 1, "page": 1, "limit": 20, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 1, "page": 1, "limit": 20, "total_pages": 1} },
  "error": null
}
```

**PATCH** approves or rejects one:

```json
{ "user_id": "user6abc", "action": "approve", "app_role_id": "app_role6a2d1c8e22260", "company_id": "company6abc123" }
```
```json
{ "user_id": "user6abc", "action": "reject", "reason": "Data tidak lengkap" }
```

- `approve` sets `account_status = 'verified'`, `app_role_id` and `company_id`. The role must be Mitra/Franchise, Abang or Outlet (403 otherwise). `company_id` defaults to the Owner's own company, and any other company is refused (403).
- `reject` sets `account_status = 'rejected'`. `reason` is echoed back but not stored.
- 404 if the user isn't a RAKI account, 409 if it isn't pending anymore.

---

### POST /account/otp.php — Request OTP

Send a one-time password to a phone number via WhatsApp.

**Auth:** None

**Rate limits:** 1 request per 3 minutes per phone number; account locked after 10 requests in 24 hours.

**Request Body:**

```json
{
  "phone_number": "628123456789"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `phone_number` | string | Yes | Phone number with country code |

**Response 200:**

```json
{
  "success": true,
  "message": "OTP sent",
  "data": {
    "phone_number": "628123456789",
    "expire_at": "2026-06-24 12:30:00",
    "wa_status": "sent"
  },
  "meta": null,
  "error": null
}
```

---

### PUT /account/otp.php — Verify OTP

Verify an OTP code and receive a JWT token.

**Auth:** None

**Request Body:**

```json
{
  "phone_number": "628123456789",
  "otp": "123456"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `phone_number` | string | Yes | Phone number used to request OTP |
| `otp` | string | Yes | 6-digit OTP code |

**Response 200:**

```json
{
  "success": true,
  "message": "Login successful",
  "data": {
    "token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
    "expires_in": 1753378800,
    "user": {
      "username": "628123456789",
      "company_id": "company6abc123",
      "role": "driver"
    }
  },
  "meta": null,
  "error": null
}
```

---

### POST /account/forgot_password.php — Request Reset OTP

Send a one-time password via WhatsApp to the number on file for an account, to start a password reset.

**Auth:** None

**Rate limits:** 10 requests per hour per IP; per number, 1 code per 3 minutes and 10 per 24 hours. Tracked separately from the login OTP rate limit.

**Request Body** (exactly one of the two):

```json
{ "username": "driver001" }
```

```json
{ "phone_number": "6281234567890" }
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `username` | string | One of | Username of the account to reset |
| `phone_number` | string | One of | WhatsApp number (`62…`, `08…` or `+62…`). A malformed number is a 422; it says nothing about any account |

**Response 200 (always the same shape, B1):**

```json
{
  "success": true,
  "message": "Jika akun terdaftar, kode OTP dikirim ke WhatsApp-nya",
  "data": {
    "username": "driver001",
    "masked_phone": null,
    "otp_expires_in": 300,
    "resend_in": 180
  },
  "meta": null,
  "error": null
}
```

The same 200 comes back whether the account does not exist, is pending or inactive, has no number, is ambiguous (one number, several accounts), is inside the resend cooldown, hit the 24 h cap, or the WhatsApp send failed, so the endpoint cannot be used to find out which usernames or numbers exist. `username` and `masked_phone` only echo what the caller typed: their own username, or `••••••` plus the last 3 digits of their own number (`null` when a username was typed). The WhatsApp message is sent after the response is flushed (php-fpm), so the response time does not depend on whether a code went out. Pending/inactive accounts are told by WhatsApp/admin, not by this API.

---

### PUT /account/forgot_password.php — Verify Reset OTP

Verify the OTP sent for a password reset and receive a short-lived reset token.

**Auth:** None

**Request Body** (`otp` plus exactly one of `username` / `phone_number`):

```json
{
  "phone_number": "6281234567890",
  "otp": "123456"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `username` | string | One of | Same identifier used to request the OTP |
| `phone_number` | string | One of | Same identifier used to request the OTP |
| `otp` | string | Yes | 6-digit OTP code |

**Response 200:**

```json
{
  "success": true,
  "message": "OTP verified",
  "data": {
    "reset_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
    "expires_in": 1753378800,
    "username": "driver001"
  },
  "meta": null,
  "error": null
}
```

`username` is revealed only here, to someone who just proved they hold the account's WhatsApp. `reset_token` is a short-lived JWT (10 minutes) that must be passed to `PATCH /account/forgot_password.php` to actually set the new password. The OTP itself is single-use and is marked consumed as soon as it's verified.

**Failures:** a wrong, expired, unknown-account or unusable code is always `422 Invalid OTP` (no `attempts_left`, no `410`). The 3rd wrong guess burns the code: `429 too_many_attempts`. A guess against an account that does not exist behaves the same (422, then 429 on the 3rd), so guessing cannot tell the two apart.

---

### PATCH /account/forgot_password.php — Reset Password

Set a new password using the reset token obtained from the OTP verification step.

**Auth:** None (requires a valid `reset_token`)

**Request Body:**

```json
{
  "reset_token": "eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9...",
  "new_password": "newSecret123"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `reset_token` | string | Yes | Token returned by the verify-OTP step |
| `new_password` | string | Yes | New password, minimum 6 characters |

**Response 200:**

```json
{
  "success": true,
  "message": "Password has been reset, please log in with your new password",
  "data": null,
  "meta": null,
  "error": null
}
```

Note: no JWT is issued here — the user must log in again with the new password via `POST /account/login.php`.

---

### GET /account/profile.php

Retrieve the authenticated user's profile.

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "User profile",
  "data": {
    "user_id": "usr_abc123",
    "username": "driver001",
    "account_status": "verified",
    "app_id": "06660e87-37e7-491b-92c3-c772130eb57c",
    "app_role_id": "driver",
    "company_id": "company6abc123",
    "phone_number": "628123456789",
    "first_name": "Budi",
    "language": "id",
    "email": "budi@example.com",
    "created_at": "2025-01-01 08:00:00",
    "updated_at": "2026-06-01 10:00:00"
  },
  "meta": null,
  "error": null
}
```

---

### PATCH /account/profile.php

Change the authenticated user's own profile. Only the fields sent are touched.

**Auth:** Bearer Token

| Field | Type | Notes |
|-------|------|-------|
| `first_name`, `language` | string | Change freely |
| `username`, `email` | string | Need `current_password`. A username change returns a fresh `token` (the JWT carries the username) |
| `phone_number` | string | Needs `current_password` **and** a code sent to the new number (two steps, below) |
| `current_password` | string | 5 wrong tries per 15 minutes lock the check |
| `phone_otp` | string | 6-digit code from step 1 of a phone change |

**Changing the phone number (B2).** A new number is saved only after its owner shows a code sent to that number over WhatsApp:

1. `PATCH { "phone_number": "0812…", "current_password": "…" }`. Other fields in the same request are saved at once; the phone is **not**. The answer carries `phone_otp_required: true`, `masked_phone` (`••••••` + last 3 digits), `otp_expires_in` (300 s) and `resend_in` (180 s), and the code goes to the new number (after the response is flushed).
2. `PATCH { "phone_number": "0812…", "current_password": "…", "phone_otp": "123456" }` saves the number and answers `changed: ["phone_number"]`.

Failures: `422` wrong, expired or already used code (the same message for all); `429` the 3rd wrong code burns it, a new code within 3 minutes, more than 5 code requests per hour per user or 10 per number per day; `409` the number belongs to another account. Codes use `otp_codes.purpose = 'change_contact'`.

**Response 200:**

```json
{
  "success": true,
  "message": "Profil berhasil diperbarui",
  "data": {
    "changed": ["first_name"],
    "phone_otp_required": true,
    "masked_phone": "••••••022",
    "otp_expires_in": 300,
    "resend_in": 180,
    "user": { "user_id": "usr_abc123", "username": "driver001", "phone_number": "628123456789" }
  },
  "meta": null,
  "error": null
}
```

`phone_otp_required`, `masked_phone`, `otp_expires_in` and `resend_in` appear only while a phone change waits for its code. `token` and `expires_in` appear only after a username change.

---

### DELETE /account/delete-account.php (D2-029)

Deletes an account from inside the app (store requirement). JSON body:

| Field | Required | Meaning |
|---|---|---|
| `username` | no | Account to delete. Empty or the caller's own username = self-deletion. |
| `current_password` | self-deletion only | The caller's current password (`422` if missing, `403` with `field: "current_password"` if wrong). |

Rules:
- **Owner / Mitra** delete a **driver (Abang) or employee (Outlet)** of an outlet they manage (no password). Other outlets: `403`.
- **Owner / Mitra** delete **their own** account with `current_password`.
- **Driver or employee** cannot delete anything in the app, themselves included: `403` "Akun driver atau karyawan tidak bisa dihapus dari dalam app...".
- Owner or Mitra accounts of other people: `403`. Unknown username: `404`.

Effect: `account_status = 'disabled'`, all sessions revoked, name replaced by a placeholder, email / phone numbers / password removed. The username row stays so transaction history still resolves. Repeating the call gives the same answer.

`200` → `{ "data": { "username": "…", "self": false, "deleted": true } }`

---

### Password change (D2-029, ganti password)

There is no separate "change password" endpoint. A signed-in user, or anyone else, uses the forgot-password flow, which only sends a code to a number that matches an active account and answers the same way whether or not it does (non-enumerating):

1. `POST /account/forgot_password.php` with `phone_number` (or `username`) → code sent by WhatsApp.
2. `PUT /account/forgot_password.php` with the same identifier and `otp` → `reset_token`.
3. `PATCH /account/forgot_password.php` with `reset_token` and `new_password` (8–72 bytes, not the shared default, not the old password).

Step 3 revokes every existing session of that user (A1-005), so the app must send the user back to login.

---

### GET /account/account.php

Get the authenticated driver's current bonus progress for the week.

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "Driver next bonus target",
  "data": {
    "current_total_item": 50,
    "current_bonus": {
      "schema_id": "schema001",
      "schema_name": "Tier 1",
      "achieved_qty": 50,
      "bonus_nominal": 100000
    },
    "next_target": {
      "schema_id": "schema002",
      "schema_name": "Tier 2",
      "target_qty": 100,
      "bonus_nominal": 200000,
      "remaining_item": 50,
      "progress_percentage": 50
    },
    "period": {
      "start": "2026-06-22",
      "end": "2026-06-28"
    }
  },
  "meta": null,
  "error": null
}
```

---

### GET /account/company.php

Get company information.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | Yes | Company ID to look up |

**Response 200:**

```json
{
  "success": true,
  "message": "Company found",
  "data": {
    "data": [
      {
        "company_id": "company6abc123",
        "company_name": "Raki Coffee Sudirman",
        "pic_contact": "628111222333"
      }
    ],
    "pagination": {
      "total": 1,
      "page": 1,
      "limit": 1,
      "total_pages": 1
    }
  },
  "meta": { "pagination": {"total": 1, "page": 1, "limit": 1, "total_pages": 1} },
  "error": null
}
```

---

## Menu

### GET /menu/menu.php

Get all menus or a single menu by ID.

**Auth:** none for active menus (public, used by the landing page). `show_all=1` also returns inactive menus and needs the Owner's Bearer Token (403 for any other role).

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `menu_id` | string | No | — | Return a single menu by ID |
| `params` | string | No | — | Search keyword |
| `page` | int | No | 1 | Page number |
| `limit` | int | No | 50 | Items per page (minimum 1) |
| `show_all` | `1` | No | — | Include inactive menus (`is_active = 0`). Requires auth |

Results are ordered by creation time. `image_url` / `thumb_url` are `null` when the menu has no photo. Photos uploaded from this release on live in the cloud bucket; older menus keep their previous URLs.

**Response 200:**

```json
{
  "success": true,
  "message": "Menu found",
  "data": {
    "data": [
      {
        "menu_id": "menu6abc123",
        "menu_name": "Kopi Susu",
        "category_id": "cat001",
        "category_name": "Coffee",
        "price": 15000,
        "image_url": "https://your-domain.com/media.php?key=raki%2Fmenu%2F2026-12%2Fkopi-susu.jpg",
        "thumb_url": "https://your-domain.com/media.php?key=raki%2Fmenu%2F2026-12%2Fkopi-susu_thumb.webp",
        "is_active": 1,
        "created_at": "2025-01-01 08:00:00"
      }
    ],
    "pagination": {
      "total": 10,
      "page": 1,
      "limit": 50,
      "total_pages": 1
    }
  },
  "meta": { "pagination": {"total": 10, "page": 1, "limit": 50, "total_pages": 1} },
  "error": null
}
```

---

### POST /menu/menu.php

Create a new menu item. Supports `multipart/form-data` for image upload.

**Auth:** Bearer Token, **Owner role only** (`app_role6902bbb67a429`, configurable with `MENU_MANAGER_ROLE_IDS`). Other roles get 403. The same applies to PUT and DELETE. A request body over the server limit (16 MB) returns 413.

**Request Body (`multipart/form-data` or `application/json`):**

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `menu_name` | string | Yes | Menu item name |
| `category_id` | string | Yes | Category ID |
| `price` | int | No | Price in IDR, must be ≥ 0 |
| `image` | file | No | Menu photo, JPG / PNG / WEBP, max 10 MB and 4000px per side. A 600px WEBP thumbnail is generated automatically |

`category_id` must exist (404 `Category not found` otherwise). Names are unique.

**Response 201:**

```json
{
  "success": true,
  "message": "New menu has been created successfully",
  "data": {
    "menu": "Kopi Susu",
    "menu_id": "menu6abc123",
    "image_url": "https://kencana.basic.box.cloudeka.id/xlabbucket-xox45z/menu/2026-10/ab12.jpg",
    "thumb_url": "https://kencana.basic.box.cloudeka.id/xlabbucket-xox45z/menu/2026-10/ab12_thumb.webp"
  },
  "meta": null,
  "error": null
}
```

---

### PUT /menu/menu.php

Update an existing menu item. To change the photo, send `multipart/form-data` with `POST /menu/menu.php` and include `menu_id` (PHP doesn't parse multipart on `PUT`).

**Auth:** Bearer Token

**Request Body (`application/json` or `multipart/form-data`):**

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `menu_id` | string | Yes | Menu ID to update |
| `menu_name` | string | No | New name |
| `category_id` | string | No | New category ID |
| `price` | int | No | New price |
| `is_active` | int | No | `1` active, `0` hidden from the POS and the public list |
| `image` | file | No | New photo. The previous photo is removed from the bucket |

`menu_name` is checked for duplicates, `category_id` must exist, and `updated_by` / `updated_at` are set.

**Response 200:**

```json
{
  "success": true,
  "message": "Menu updated successfully",
  "data": null,
  "meta": null,
  "error": null
}
```

---

### DELETE /menu/menu.php

**Auth:** Bearer Token | **Query Param:** `?menu_id=menu6abc123` | **Response 200** · also removes the menu's photos from the bucket. To hide a menu but keep its history, set `is_active = 0` instead.

---

### GET /menu/category.php

Get all menu categories or a single category.

**Auth:** Bearer Token. Reading is open to any logged-in role; `POST`, `PUT` and `DELETE` are **Owner only** (`app_role6902bbb67a429`), other roles get 403.

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `category_id` | string | No | — | Return single category |
| `params` | string | No | — | Search keyword |
| `page` | int | No | 1 | Page number |
| `limit` | int | No | 10 | Items per page |

**Response 200:**

```json
{
  "success": true,
  "message": "Category found",
  "data": {
    "data": [
      { "category_id": "cat001", "category_name": "Coffee" }
    ],
    "pagination": { "total": 3, "page": 1, "limit": 10, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 3, "page": 1, "limit": 10, "total_pages": 1} },
  "error": null
}
```

**POST** — `{ "category_name": "Coffee" }` → 201  
**PUT** — `{ "category_id": "cat001", "category_name": "Hot Coffee" }` → 200. Names are trimmed and must be unique (422 otherwise); sets `updated_by` / `updated_at`.  
**DELETE** — `?category_id=cat001` → 200. **409** `Can't delete this category: N menu(s) still use it…` while any menu (active or not) is in the category, and 409 while a promo still targets it. Move or delete those menus first.

---

### GET /menu/package.php

Get all menu packages or a single package.

**Auth:** Bearer Token. `POST`, `PUT` and `DELETE` are **Owner only** (`app_role6902bbb67a429`), other roles get 403. A body over the server limit (16 MB) returns 413.

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `package_id` | string | No | — | Return single package |
| `params` | string | No | — | Search keyword |
| `page` | int | No | 1 | Page number |
| `limit` | int | No | 20 | Items per page |

**Response 200:**

```json
{
  "success": true,
  "message": "Package found",
  "data": {
    "data": [
      {
        "package_id": "pkg001",
        "package_name": "Bundle Hemat",
        "package_price": 25000,
        "image_url": "https://getmovira.com/raki-uploads/package/2026-09/ab12.jpg",
        "thumb_url": "https://getmovira.com/raki-uploads/package/2026-09/ab12.jpg",
        "menus": [
          { "menu_id": "menu001", "menu_name": "Kopi Susu" },
          { "menu_id": "menu002", "menu_name": "Snack" }
        ]
      }
    ],
    "pagination": { "total": 2, "page": 1, "limit": 20, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 2, "page": 1, "limit": 20, "total_pages": 1} },
  "error": null
}
```

**POST Request Body:**

```json
{
  "package_name": "Bundle Hemat",
  "package_price": 25000,
  "menu_ids": ["menu001", "menu002"]
}
```

**PUT** — `{ "package_id": "pkg001", "package_name": "...", "package_price": 0, "menu_ids": [] }` → 200. `package_name` must be unique and non-empty, `package_price` ≥ 0, `menu_ids` a non-empty list of active menus (422 / 404 with the offending id). With a new `image` the old photo is removed from the bucket.  
**DELETE** — `?package_id=pkg001` → 200, and its photos are removed from the bucket. **409** `Can't delete this package: it appears in N sale(s)…` once the package has been sold, because sales history needs it.

`image_url` / `thumb_url` are `null` when the package has no photo (same meaning as on menus).

**Photo upload:** send `POST` as `multipart/form-data` with an `image` file (JPG, PNG or WEBP) and the other fields as form fields. `menu_ids` can be `menu_ids[]` fields, a JSON string (`["menu001","menu002"]`) or `menu001,menu002`. Include `package_id` to update an existing package, since PHP doesn't parse multipart bodies on `PUT`. JSON `POST`/`PUT` work as before.

---

### GET /menu/ingredient.php

Get all ingredients or a single ingredient.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `ingredient_id` | string | No | — | Return single ingredient |
| `params` | string | No | — | Search keyword |
| `page` | int | No | 1 | Page |
| `limit` | int | No | 10 | Items per page |

**Response 200:**

```json
{
  "success": true,
  "message": "Ingredient found",
  "data": {
    "data": [
      {
        "ingredient_id": "ingredients6abc",
        "ingredient_name": "Susu Full Cream",
        "uom_name": "Liter",
        "category_name": "Dairy",
        "price": 18000
      }
    ],
    "pagination": { "total": 5, "page": 1, "limit": 10, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 5, "page": 1, "limit": 10, "total_pages": 1} },
  "error": null
}
```

**POST Request Body:**

```json
{
  "ingredient_name": "Susu Full Cream",
  "ingredient_category": "category6abc",
  "uom": "uom6abc",
  "sku": "SKU-001",
  "company_id": "company6abc123",
  "is_active": true,
  "price": 18000
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `ingredient_name` | string | Yes | Ingredient name |
| `ingredient_category` | string | Yes | Ingredient category ID |
| `uom` | string | Yes | Unit of Measurement ID |
| `sku` | string | No | Stock Keeping Unit code |
| `company_id` | string | Yes | Company ID |
| `is_active` | bool | No | Active status |
| `price` | int | Yes | Price per UOM |

**PUT** — `{ "ingredient_id": "...", ...fields }` → 200. Any of `ingredient_name`, `ingredient_category`, `uom`, `sku`, `price`, `is_active` (0/1). The name must be unique within the ingredient's company, the category and UOM must exist, `price` ≥ 0 (all 422).  
**DELETE** — `?ingredient_id=...` → 200. **409** `Can't delete this ingredient: it is used in N supply order(s)`.

**Auth:** reading is open to any logged-in role; `POST`, `PUT` and `DELETE` are **Owner only** (`app_role6902bbb67a429`), other roles get 403.

---

### /menu/ingredient_category.php

Full CRUD for ingredient categories. Reading is open to any logged-in role; `POST`, `PUT` and `DELETE` are **Owner only** (`app_role6902bbb67a429`), other roles get 403.

**POST** — `{ "category_name": "Dairy" }` → 201  
**PUT** — `{ "category_id": "...", "category_name": "..." }` → 200. Names are trimmed and must be unique (422 otherwise).  
**DELETE** — `?category_id=...` → 200. **409** `Can't delete this ingredient category: N ingredient(s) still use it…` while any ingredient is in it.  
**GET** — `?category_id=...` or `?params=...&page=1&limit=10` → 200

---

## Session

### POST /session/start.php

Start a new work session for a driver.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "company_id": "company6abc123",
  "cash_start": 100000,
  "stock": [
    { "menu_id": "menu001", "qty_start": 50 },
    { "menu_id": "menu002", "qty_start": 30 }
  ]
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `company_id` | string | Yes | Company ID |
| `cash_start` | int | Yes | Starting cash amount (IDR) |
| `stock` | array | Yes | Array of `{ menu_id, qty_start }` |

**Response 200:**

```json
{
  "success": true,
  "message": "Session started",
  "data": {
    "session_id": "ses_6abc123",
    "company_id": "company6abc123",
    "user_id": "driver001",
    "started_at": "2026-06-24 08:00:00",
    "ended_at": null,
    "cash_start": 100000,
    "cash_end": null,
    "status": "active",
    "stock": [
      { "menu_id": "menu001", "menu_name": "Kopi Susu", "qty_start": 50, "qty_end": null }
    ]
  },
  "meta": null,
  "error": null
}
```

---

### POST /session/end.php

Close the current active session.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "cash_end": 350000
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `cash_end` | int | Yes | Closing cash amount (IDR) |

`total_cash` includes both `cash` and `edc_flazz` payments (EDC/Flazz settles like cash for drawer reconciliation — see `EDC_FLAZZ_PAYMENT_METHOD.md`). `total_qris` is `qris` only. `total_sales = total_cash + total_qris`.

**Response 200:**

```json
{
  "success": true,
  "message": "Session closed successfully",
  "data": {
    "session_id": "ses_6abc123",
    "started_at": "2026-06-24 08:00:00",
    "ended_at": "2026-06-24 18:30:00",
    "duration_minutes": 630,
    "total_cup_start": 80,
    "total_cup_sold": 65,
    "total_transaction": 42,
    "total_cash": 500000,
    "total_qris": 300000,
    "total_sales": 800000,
    "cash_start": 100000,
    "cash_end": 350000
  },
  "meta": null,
  "error": null
}
```

---

### GET /session/active.php

Get the active session for a specific driver.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | Yes | Company ID |
| `username` | string | Yes | Driver username |

**Response 200 (session found):**

```json
{
  "success": true,
  "message": "Active session found",
  "data": {
    "session_id": "ses_6abc123",
    "company_id": "company6abc123",
    "user_id": "driver001",
    "started_at": "2026-06-24 08:00:00",
    "status": "active",
    "payment_summary": {
      "cash_amount": 500000,
      "qris_amount": 300000,
      "transfer_amount": 0,
      "qris_midtrans_amount": 0,
      "total_transactions": 10,
      "grand_total_amount": 800000
    },
    "stock": [
      {
        "menu_id": "menu001",
        "menu_name": "Kopi Susu",
        "image_url": "https://your-domain.com/media.php?key=raki%2Fmenu%2F2026-12%2Fkopi-susu.jpg",
        "price": 15000,
        "qty_start": 50,
        "qty_end": null,
        "qty_sold": 25,
        "qty_left": 25
      }
    ]
  },
  "meta": null,
  "error": null
}
```

`payment_summary.cash_amount` sums both `cash` and `edc_flazz` payments (see `EDC_FLAZZ_PAYMENT_METHOD.md`).

**Response 200 (no active session):**

```json
{
  "success": true,
  "message": "No active session",
  "data": null,
  "meta": null,
  "error": null
}
```

---

### GET /session/active-drivers.php

Get all active drivers and their stock for the authenticated user's company.

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "Active drivers found",
  "data": [
    {
      "session_id": "ses_6abc123",
      "company_id": "company6abc123",
      "user_id": "driver001",
      "username": "driver001",
      "phone_number": "628123456789",
      "started_at": "2026-06-24 08:00:00",
      "ended_at": null,
      "cash_start": 100000,
      "cash_end": null,
      "status": "active",
      "menus": [
        {
          "menu_id": "menu001",
          "menu_name": "Kopi Susu",
          "category_name": "Coffee",
          "image_url": "...",
          "qty_start": 50,
          "qty_sold": 25,
          "qty_left": 25,
          "price": 15000
        }
      ],
      "payments": [
        { "payment_method": "cash", "total_amount": 375000 }
      ]
    }
  ],
  "meta": null,
  "error": null
}
```

---

### GET /session/driver-stats.php

Get weekly performance statistics for a driver.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | No | Defaults to token's `company_id` |
| `username` | string | No | Defaults to token's `username` |

**Response 200:**

```json
{
  "success": true,
  "message": "Driver stats found",
  "data": {
    "cup_sold": 85,
    "cup_target": 150,
    "cup_sold_today": 12,
    "revenue_today": 180000,
    "week_range": "22 – 28 Jun 2026",
    "period": { "start": "2026-06-22", "end": "2026-06-28" },
    "weekly_data": [
      { "date": "2026-06-22", "day": "Mon", "cups": 15 },
      { "date": "2026-06-23", "day": "Tue", "cups": 20 }
    ],
    "tier_info": {
      "current_tier": {
        "schema_id": "schema001",
        "schema_name": "Tier 1",
        "target_qty": 50,
        "bonus_nominal": 100000
      },
      "next_tier": {
        "schema_id": "schema002",
        "schema_name": "Tier 2",
        "target_qty": 100,
        "bonus_nominal": 200000,
        "cups_to_next": 15,
        "progress_percentage": 85
      }
    },
    "top_product": {
      "menu_name": "Kopi Susu",
      "total_qty": 55,
      "total_revenue": 825000
    }
  },
  "meta": null,
  "error": null
}
```

---

## Offline POS

Used by the POS when the device loses internet (raki-dashboard `docs/pos-offline-mode-requirements.md`). Schema: `migrations/010_pos_offline_sync.sql`.

### GET /pos/menu-snapshot.php

The menu source of both POS screens, online and offline (the device keeps the last copy). Query: `company_id` (optional, defaults to the token's outlet; other outlets only with access).

**Response 200 (`data`):**

| Field | Meaning |
|-------|---------|
| `version` | sha1 of the snapshot. Changes when any price, rule, or availability changes. The device redraws the menu when it changes |
| `menus` | Active, unarchived menus, in the order of `GET /menu/menu.php`, with `price`, category, `sell_outlet`, `sell_abang`, `sugar_ice` |
| `packages` | Active, unarchived packages whose menus are all on sale, newest first, with `package_price`, sales channel, availability fields, and `menu_ids` (the components). The selling days/hours are NOT applied: the device checks them against its clock |
| `promos` | Active promos for the company, with their rules as the promo engine reads them (see [Promo](#promo)) |
| `vouchers` | Active, unexpired vouchers for the company: `voucher_code` (plain code) or `unique_codes_left` (how many unused codes of a batch remain; the codes are not sent), `discount_*`, `min_transaction`, `usage_type`, `max_total_usage`, `used_count`, `channels`, `company_ids`, `scope` |
| `generated_at` | Jakarta time the snapshot was made |

The server still recalculates every sale on sync. The snapshot is only what the device needs to show the right price.

### POST /pos/sync.php

Sends the saved offline sales in one request. Maximum 50 per request.

**Request body:**

```json
{
  "transactions": [
    {
      "client_transaction_id": "3f1c2a9e-8d4b-4e7a-9b1f-2a6c5d7e8f90",
      "occurred_at": "2026-12-12T18:04:10+07:00",
      "company_id": "company6abc123",
      "items": [{ "menu_id": "menu001", "quantity": 2, "unit_price": 15000 }],
      "payments": [{ "payment_method": "cash", "amount": 30000 }],
      "apply_promo": true,
      "latitude": -6.2088,
      "longitude": 106.8456
    }
  ]
}
```

Top-level `sent_at` (ISO 8601, optional) is the device clock at the moment of sending; the server compares it with its own.

Each transaction takes the same fields as [POST /transaction/index.php](#post-transactionindexphp), including `member_user_id` for the stamp (A2-031). `occurred_at` is required here. Each sale is saved on its own, so one rejected sale does not stop the others.

**Response 200 (`data`):**

```json
{
  "results": [
    { "client_transaction_id": "3f1c…", "status": "created", "transaction_id": "trx…", "queue_number": 12, "total_amount": 30000, "sync_diff_amount": null, "stock_overrun": false },
    { "client_transaction_id": "9a2b…", "status": "duplicate", "transaction_id": "trx…", "queue_number": 11, "total_amount": 15000, "stock_overrun": true },
    { "client_transaction_id": "c7d0…", "status": "rejected", "reason": "occurred_at ada di masa depan" }
  ],
  "summary": { "created": 1, "stock_overrun": 1, "duplicate": 1, "rejected": 1, "error": 0 }
}
```

- `created`: saved now. `sync_diff_amount` is set when the device total differed from the server total.
- `stock_overrun`: `true` when this sale took a menu past its work session's stock (`work_session_stock.qty_start`), counting the session's sales up to this sale's `transaction_date`. The sale is still saved and never refused for stock. The flag is stored on the transaction (`transaction.stock_overrun`, migration `011_pos_stock_overrun.sql`) for reconciliation. Menus with no session stock row are not checked. `summary.stock_overrun` counts the created sales with the flag.
- `clock_flags` (on `created` only): `device_clock` when `sent_at` differs from the server clock by more than 5 minutes, `late_sync` when `occurred_at` is more than 24 h before the sync. The sale is saved as sent; each flagged sale is written to `app_audit_log` (action `pos.clock_flag`, kept 90 days).
- `duplicate`: this `client_transaction_id` was saved before. Nothing new was recorded. `stock_overrun` is the saved value.
- `rejected`: a validation error (422 rules), with `reason`. The device should keep the sale for review.
- `error`: the server failed on this sale. Safe to retry with the same `client_transaction_id`.

Queue numbers for Outlet sales are issued here, in the order the sales are synced.

## POS QRIS

### GET /pos/qris-static.php

Retrieve the static QRIS code for a company.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | Yes | Company ID |

**Response 200:**

```json
{
  "success": true,
  "message": "Static QRIS found",
  "data": [
    {
      "payment_id": "pay6abc",
      "company_id": "company6abc123",
      "qris_string": "00020101...",
      "qris_image_url": "https://your-domain.com/qris/company6abc123.png"
    }
  ],
  "meta": null,
  "error": null
}
```

---

## Transaction

### POST /transaction/index.php

Create a sale transaction. Supports single menus or packages. The sum of all `payments[].amount` **must equal** the computed total of all items.

**Member stamp (A2-031 / B8):** send `member_user_id` (the member id of the scanned card) to earn 1 stamp = 1 point for the paid sale. 10 points buy any reward with `point_cost = 10` (see `POST /reward/redeem.php`). An unknown member on an online sale is refused with 422 `reason: member_not_found`. Voiding, refunding or deleting the sale takes its stamp back. Points never expire.

**Prices (D2-033):** online items are priced by the server from the catalog. A `unit_price` that differs from the current menu/package price is refused with 409 `reason: price_changed`. Client totals are checked against the server total.

**Backdated sales (D2-033):** an Owner/Mitra sale whose `transaction_date` is before today (or an edit that moves the sale to an earlier day) must send `reason` (min 3 characters). It is written to the audit log.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "company_id": "company6abc123",
  "items": [
    { "menu_id": "menu001", "quantity": 2, "unit_price": 15000 },
    { "package_id": "pkg001", "quantity": 1, "unit_price": 25000 }
  ],
  "payments": [
    { "payment_method": "cash", "amount": 40000 },
    { "payment_method": "qris", "amount": 15000 }
  ],
  "transaction_date": "2026-06-24 10:30:00"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `company_id` | string | Yes | Company ID |
| `items` | array | Yes | Each item needs either `menu_id` or `package_id`, plus `quantity` and `unit_price` |
| `payments` | array | Yes | Methods: `cash`, `qris`, `edc_flazz`. Sum must equal total. Optional `reference_no` (EDC receipt number, max 50 chars) is stored for `edc_flazz` and ignored on other methods |
| `transaction_date` | datetime | No | Defaults to current Jakarta datetime. Only the date part is stored |
| `apply_promo` | bool | No | Opt in to the server-side [promo](#promo) discount. See below |
| `client_transaction_id` | string (UUID) | No | Offline queue only. The device's id for this sale. A repeat with a saved id returns that sale with **200** and `"duplicate": true` instead of recording it again. Stored per company (unique) |
| `occurred_at` | string (ISO 8601) | No | Offline queue only. When the sale happened on the device. Becomes `transaction_date` (the day) and `created_at` (the time of day). The moment it reached the server is `synced_at`. Rejected with 422 if more than 5 min in the future or older than 72 h (`OFFLINE_SYNC_MAX_AGE_HOURS`). Sets `synced_at` |
| `latitude`, `longitude` | number | No | Driver GPS, sent together or not at all. Stored on the sale. The native app sends it; the web does not |

**Offline sync (`occurred_at`):** the server recomputes the total from its own prices and always applies promo/voucher rules (`apply_promo` is ignored for these requests). If the payments add up to what the device computed but not to the server total, the sale is still saved and `sync_diff_amount` holds `paid − server total`. Without `occurred_at`, a mismatch is still a 422.

**Response 201:**

```json
{
  "success": true,
  "message": "Transaction created",
  "data": {
    "transaction_id": "trx6abc123",
    "company_id": "company6abc123",
    "transaction_date": "2026-06-24 10:30:00",
    "total_amount": 55000,
    "queue_number": 23,
    "items": [
      { "detail_id": "trd001", "menu_id": "menu001", "quantity": 2, "subtotal": 30000 },
      { "detail_id": "trd002", "menu_id": "menu003", "quantity": 1, "subtotal": 25000 }
    ]
  },
  "meta": null,
  "error": null
}
```

`queue_number` (No. Antrian) is issued for sales by the **Outlet** role, from the same per-company, per-day counter as `POST /pos/queue-next.php` and in the same DB transaction as the sale. The day is the real date, not `transaction_date`. Other roles get `null`.

#### Promo discount (`apply_promo`)

Without `apply_promo` the endpoint behaves exactly as described above. With `"apply_promo": true` the server re-evaluates the company's active promos (the same evaluation as [`POST /promo/check.php`](#post-promocheckphp)) and never trusts a client-side discount:

- `payments[].amount` must add up to the **discounted** total, not the gross one. If they don't, the response is `422` and `data` carries `gross_amount`, `discount_amount`, `total_amount` and `promo` so the POS can refresh.
- A discounted sale is stored **net**: `transaction.total_amount` and each `transaction_detail.subtotal` are after discount (so dashboards and cash reconciliation stay consistent). The total discount is in `transaction.discount_amount`, each line's share in `transaction_detail.discount_amount` (gross line value = `subtotal + discount_amount`), and `transaction_promo` records which promo applied.
- If no promo applies, the sale is saved at full price, and the response still includes `promo: null`.
- `apply_promo` requires `promo/promo_migration.sql` to have been applied; requests without it never touch the new objects.

Extra fields in the `201` response when `apply_promo` was sent:

```json
{
  "data": {
    "total_amount": 28000,
    "gross_amount": 31000,
    "discount_amount": 3000,
    "promo": { "promo_id": "promo6abc", "promo_name": "Monday Bestie Day", "promo_type": "buy_n_nominal_off", "applications": 1, "cap_reached": false, "discount_amount": 3000, "next_reward": { "items_needed": 2, "discount_amount": 3000 } },
    "items": [
      { "detail_id": "trd001", "menu_id": "menu001", "quantity": 1, "subtotal": 14451, "discount_amount": 1549 }
    ]
  }
}
```

---

### GET /transaction/index.php

Get all transactions (paginated) or a single transaction by ID.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `trx_id` | string | No | — | Return single transaction detail |
| `company_id` | string | No | — | Filter by company |
| `username` | string | No | — | Filter by creator |
| `page` | int | No | 1 | Page number |
| `limit` | int | No | 10 | Items per page |

List results are always sorted by `transaction_date DESC, created_at DESC` (newest first) — safe to rely on this for "recent activity" widgets without extra client-side sorting.

**Response 200 (list):**

```json
{
  "success": true,
  "message": "Success",
  "data": {
    "transactions": [
      {
        "transaction_id": "trx6abc123",
        "company_id": "company6abc123",
        "company_name": "Raki Coffee Sudirman",
        "transaction_date": "2026-06-24",
        "total_amount": 55000,
        "total_item": 3,
        "created_by": "driver001",
        "created_at": "2026-06-24 10:30:00"
      }
    ],
    "pagination": {
      "total": 100,
      "page": 1,
      "limit": 10,
      "total_pages": 10
    }
  },
  "meta": { "pagination": {"total": 100, "page": 1, "limit": 10, "total_pages": 10} },
  "error": null
}
```

**Response 200 (single, with `trx_id`):**

```json
{
  "success": true,
  "message": "Transaction detail fetched",
  "data": {
    "transaction": {
      "transaction_id": "trx6abc123",
      "company_id": "company6abc123",
      "transaction_date": "2026-06-24 10:30:00",
      "total_item": 3,
      "total_amount": 55000,
      "created_by": "driver001",
      "created_at": "2026-06-24 10:30:00",
      "updated_at": "2026-06-24 10:30:00",
      "updated_by": "driver001",
      "queue_number": 23
    },
    "items": [
      { "detail_id": "trd001", "menu_id": "menu001", "menu_name": "Kopi Susu", "package_id": null, "package_name": null, "quantity": 2, "subtotal": 30000 }
    ],
    "payments": [
      { "payment_method": "edc_flazz", "amount": 55000, "reference_no": "004512" }
    ]
  },
  "meta": null,
  "error": null
}
```

---

### GET /pos/history.php

The POS "Riwayat Transaksi" modal: filtered, paginated sales with their lines, payments and a summary.

**Auth:** Bearer Token. Owner/Mitra see the whole company (optionally one cashier via `username`). Every other role only sees its own sales (`created_by` = token username) and must pass its own `company_id` (403 otherwise).

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `company_id` | string | Yes | — | |
| `start_date` | `YYYY-MM-DD` | No | — | Inclusive, on the sale's (Jakarta) date. Omit both dates for "Semua" |
| `end_date` | `YYYY-MM-DD` | No | — | Inclusive |
| `search` | string | No | — | Case-insensitive substring of a menu **or** package name. A sale matches if any of its lines does |
| `username` | string | No | — | Owner/Mitra only; ignored for other roles |
| `page` / `limit` | int | No | 1 / 10 | `limit` max 100. Newest first (`transaction_date DESC, created_at DESC`) |

**Response 200:**

```json
{
  "success": true,
  "message": "Success",
  "data": {
    "summary": { "transaction_count": 42, "items_sold": 97, "total_revenue": 1250000 },
    "transactions": [
      {
        "transaction_id": "trx6abc123",
        "transaction_date": "2026-09-24",
        "created_at": "2026-09-24 10:30:00",
        "queue_number": 23,
        "total_item": 3,
        "gross_amount": 31000,
        "discount_amount": 3000,
        "total_amount": 28000,
        "promo_name": "Monday Bestie Day",
        "lines": [
          { "menu_id": "menu001", "package_id": null, "name": "Aren Latte", "quantity": 2, "unit_price": 8000, "subtotal": 16000, "sugar_level": "Less Sugar", "ice_level": "Normal" },
          { "menu_id": null, "package_id": "pkg001", "name": "Bundle 2 Raki Signature Aren 500ML", "quantity": 1, "unit_price": 15000, "subtotal": 15000, "sugar_level": null, "ice_level": null }
        ],
        "payments": [ { "payment_method": "edc_flazz", "amount": 28000, "reference_no": "004512" } ]
      }
    ],
    "pagination": { "total": 42, "page": 1, "limit": 10, "total_pages": 5 }
  },
  "meta": { "pagination": {"total": 42, "page": 1, "limit": 10, "total_pages": 5} },
  "error": null
}
```

- `summary` covers every sale matching the filters, not just the page. `items_sold` = sum of `total_item`, where each menu inside a package counts. `total_revenue` = sum of `total_amount`, net of promo.
- `transaction_date` is date-only (that's how it's stored). Use `created_at` for the time the sale was saved.
- `lines[].unit_price` / `subtotal` are **before** promo, so they add up to `gross_amount`. The discount is `discount_amount` / `promo_name`.
- Package lines: sales saved from this release on come back as one package line. Older sales stored only the component menus, so their packages appear as separate menu lines with the package price split between them, and searching by package name won't find them.
- `queue_number` is `null` for sales without one.

---

### DELETE /transaction/index.php

Delete a transaction and all its line items. The `reason` query parameter is required (min 3 characters, 422 otherwise) and is written to the audit trail (D2-033). The sale's stamp is taken back (A2-031).

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `transaction_id` | string | Yes | Transaction ID to delete |

**Response 200:**

```json
{
  "success": true,
  "message": "Transaction deleted successfully",
  "data": null,
  "meta": null,
  "error": null
}
```

Hard delete is the Owner's emergency path. To cancel a sale normally use [`POST /transaction/void.php`](#post-transactionvoidphp), which keeps the sale on record.

---

### POST /transaction/void.php

Cancels a sale without deleting it (A2-029). The row gets `status = "voided"`, who and why; omzet, setoran, bonus cups, session stock, voucher use and every report read `status = 'completed'` only. A voucher code used by the sale becomes usable again. Owner / Mitra only (403 otherwise).

**Body:** `{ "transaction_id": "trx...", "reason": "min 3, max 255 characters" }`

**Response 200:** `data: { "transaction_id": "trx...", "status": "voided" }`

**Errors:** 422 reason missing or too short · 404 not found · 403 outlet not accessible · 409 with `data.reason`:
`day_closed` (that day's setoran is finished: reopen it, or make a refund), `has_refund`, `already_voided`.

An edit (`PUT /transaction/index.php`) of a voided or refunded sale is refused with 409 (`voided` / `has_refund`). Its stamp (point) is not touched: a void takes it back.

---

### POST /transaction/refund.php

Gives money back for part or all of a sale. The sale row is unchanged; the refund is stored on **today's date**, not the sale's date, so a finished setoran never changes. Reports and setoran subtract it on its own date (cash refunds reduce the cash the cashier hands in; dashboard, WA recap and finance omzet/royalty subtract all refunds). Owner / Mitra only.

**Body:** `{ "transaction_id": "trx...", "amount": 15000, "method": "cash", "reason": "min 3 characters", "items": [{ "detail_id": "trd...", "quantity": 1 }] }`

Rules: the sale is `completed`; at most 7 days old (409 `refund_window_passed`); `method` is one the sale was paid with (422); total refunded never exceeds `total_amount` (422, `data.max_refund`); `items` is optional: each `detail_id` (from `pos/history.php` `lines[].detail_id`; a package line is refunded as a whole) gives `quantity` cups back, so bonus cups, session stock and cup reports stop counting them (needs migration 021). Without `items` only money is returned. Errors: 422 item not on the sale / more than what is left.

**Response 201:** `data: { refund_id, transaction_id, amount, total_refunded, remaining }`

### GET /transaction/refund.php?transaction_id=...

`data: { refunds: [{ refund_id, refund_date, amount, method, reason, items, created_by, created_at }] }`

`GET /transaction/index.php` now takes `?status=completed|voided|all` (default `completed`), returns `status` and `void_reason` on each row, and its `?trx_id=` detail adds `status`, `voided_at`, `voided_by`, `void_reason` and `refunds[]`. `pos/history.php` lists completed sales only, and each sale carries `refunded_amount`, with `lines[].detail_id` and `lines[].refunded_quantity`; `total_item` is net of item refunds.

---

## Dashboard

### GET /dashboard/index.php

Get the monthly + today dashboard overview for a company, a payment method breakdown for a custom date range, or a bulk snapshot of every outlet a multi-outlet owner can see.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | Yes (default dashboard only) | Company ID |
| `action` | string | No | `payment_method_summary` for payment breakdown, or `all_outlets_summary` for the multi-outlet grid |
| `start_date` | date | Conditional | Required when `action=payment_method_summary` (`YYYY-MM-DD`) |
| `end_date` | date | Conditional | Required when `action=payment_method_summary` (`YYYY-MM-DD`) |

**Response 200 (default dashboard — current month + today):**

```json
{
  "success": true,
  "message": "Dashboard fetched",
  "data": {
    "period": { "start": "2026-06-01", "end_exclusive": "2026-07-01" },
    "revenue_this_month": 8500000,
    "cups_this_month": 420,
    "avg_daily_revenue": 283333.33,
    "revenue_today": 320000,
    "cups_today": 18,
    "transactions_today": 9,
    "active_drivers_today": 3,
    "top_menus": [
      { "menu_id": "menu001", "menu_name": "Kopi Susu", "total_cups": 180, "total_revenue": 2700000 }
    ],
    "menu_performance": [
      { "menu_id": "menu001", "menu_name": "Kopi Susu", "total_cups": 180, "total_revenue": 2700000 }
    ]
  },
  "meta": null,
  "error": null
}
```

`revenue_today` / `cups_today` / `transactions_today` are scoped to the current calendar day (`Asia/Jakarta`), separate from the monthly rollup. `active_drivers_today` counts distinct drivers with a `work_session` whose `status = 'active'` right now.

**Response 200 (`action=payment_method_summary`):**

```json
{
  "success": true,
  "message": "Payment method summary fetched",
  "data": {
    "period": { "start_date": "2026-06-01", "end_date": "2026-06-24" },
    "summary": [
      { "payment_method": "cash", "total_amount": 5200000 },
      { "payment_method": "qris", "total_amount": 3300000 }
    ]
  },
  "meta": null,
  "error": null
}
```

**Response 200 (`action=all_outlets_summary`):**

```json
{
  "success": true,
  "message": "All outlets summary fetched",
  "data": [
    {
      "company_id": "company6902bb9927d0a",
      "company_name": "Raki Tangerang",
      "revenue_this_month": 8500000,
      "cups_this_month": 420,
      "driver_count": 3,
      "active_drivers_today": 1
    },
    {
      "company_id": "company69610d4cbf6a1",
      "company_name": "Raki Tangerang 2",
      "revenue_this_month": 4100000,
      "cups_this_month": 210,
      "driver_count": 12,
      "active_drivers_today": 2
    }
  ],
  "meta": null,
  "error": null
}
```

`company_id`/`start_date`/`end_date` are not used for this action. The requesting owner's outlets are resolved server-side: multi-outlet owners exist as one `app_user` row per outlet sharing the same `email`, so the endpoint finds every `company_id` tied to accounts with that email and the same role as the caller. If the caller's email is blank or has no siblings, the array falls back to a single entry for the caller's own `company_id` (from the JWT).

---

### GET /dashboard/payments_live.php

Money taken per payment method for one day, for finance to check against what the outlets report. Powers the dashboard's "Pembayaran Hari Ini" card, which polls it.

**Auth:** Bearer Token (caller must have access to `company_id`)

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | Yes | Company ID |
| `date` | date | No | `YYYY-MM-DD`, defaults to today |

**Response 200:**

```json
{
  "success": true,
  "message": "Live payments fetched",
  "data": {
    "date": "2026-10-23",
    "total_amount": 1250000,
    "total_trx": 41,
    "methods": [
      { "payment_method": "cash", "total_amount": 700000, "trx_count": 22 },
      { "payment_method": "qris", "total_amount": 400000, "trx_count": 14 },
      { "payment_method": "edc_flazz", "total_amount": 150000, "trx_count": 5 }
    ]
  },
  "meta": null,
  "error": null
}
```

Amounts sum `transaction_payment.amount`, so a split payment counts once in each method. `edc_flazz` is its own row (it is only folded into cash by the session endpoints). `trx_count` is per method, so the counts can add up to more than `total_trx` when payments are split.

### GET /dashboard/statistic.php

Get advanced analytics for a date range. The range is at most 365 days between `start_date` and `end_date` (422 otherwise).

The answer is cached per user, role, company and query: 60 seconds for a range that includes today, 15 minutes for a finished range. Any successful write request (POST/PUT/PATCH/DELETE) clears the cache, so a new sale shows up on the next read. The header `X-Cache` is `HIT` or `MISS`. `finance/report.php` works the same way and has the same 365-day limit.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `company_id` | string | No | all companies | Filter by company |
| `start_date` | date | No | 30 days ago | Start of range (`YYYY-MM-DD`) |
| `end_date` | date | No | today | End of range (`YYYY-MM-DD`) |

**Response 200:**

```json
{
  "success": true,
  "message": "Statistic fetched",
  "data": {
    "filter": {
      "company_id": "company6abc123",
      "start_date": "2026-05-25",
      "end_date": "2026-06-24",
      "mode": "single_company"
    },
    "summary": {
      "avg_order_value": 31250.5,
      "total_trx": 320,
      "total_revenue": 10000000
    },
    "payment_method": [
      { "payment_method": "cash", "total_trx": 6000000, "percentage": 60.0 },
      { "payment_method": "qris", "total_trx": 4000000, "percentage": 40.0 }
    ],
    "menu_revenue": [
      { "menu_name": "Kopi Susu", "total_trx": 2700000, "total_qty": 180 }
    ],
    "revenue_by_creator": [
      { "created_by": "driver001", "total_trx": 5000000 }
    ],
    "revenue_by_date": [
      { "trx_date": "2026-06-24", "total_trx": 450000 }
    ],
    "trx_count_by_date": [
      { "trx_date": "2026-06-24", "trx_count": 18 }
    ],
    "cashier_performance": [
      { "created_by": "driver001", "trx_count": 180, "total_trx": 5000000 }
    ],
    "ingredient_purchase": [
      { "ingredient_name": "Susu Full Cream", "company_name": "Raki Coffee Sudirman", "total_trx": 500000 }
    ],
    "purchase_by_date": [
      { "order_date": "2026-06-20", "total_purchase": 800000 }
    ]
  },
  "meta": null,
  "error": null
}
```

---

## Reward

### GET /reward/catalog.php

Get the reward catalog. **No authentication required.**

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `company_id` | string | Yes | — | Company ID |
| `reward_id` | string | No | — | Return single reward |
| `search` | string | No | — | Search keyword |
| `page` | int | No | 1 | Page number |
| `limit` | int | No | 10 | Items per page |

**Response 200:**

```json
{
  "success": true,
  "message": "Reward catalog",
  "data": {
    "data": [
      {
        "reward_id": "reward6abc",
        "reward_name": "Free Coffee",
        "point_cost": 500,
        "description": "Redeem for 1 free Kopi Susu",
        "image_url": "https://your-domain.com/media.php?key=raki%2Fmenu%2F2026-12%2Ffree-coffee.jpg",
        "stock": 10,
        "is_active": 1,
        "valid_from": "2026-01-01",
        "valid_until": "2026-12-31"
      }
    ],
    "pagination": { "current_page": 1, "limit": 10, "total_data": 5, "total_page": 1 }
  },
  "meta": { "pagination": {"current_page": 1, "limit": 10, "total_data": 5, "total_page": 1} },
  "error": null
}
```

---

### POST /reward/catalog.php

**Auth:** Bearer Token

**Request Body:**

```json
{
  "reward_name": "Free Coffee",
  "point_cost": 500,
  "description": "Redeem for 1 free Kopi Susu",
  "image_url": "https://...",
  "stock": 10,
  "is_active": 1,
  "valid_from": "2026-01-01",
  "valid_until": "2026-12-31"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `reward_name` | string | Yes | Reward name |
| `point_cost` | int | Yes | Points required (> 0) |
| `description` | string | No | Description |
| `image_url` | string | No | Image URL |
| `stock` | int | No | Available stock |
| `is_active` | int | No | `0` or `1` (default `1`) |
| `valid_from` | date | No | Validity start (`YYYY-MM-DD`) |
| `valid_until` | date | No | Validity end (`YYYY-MM-DD`) |

**Response 201**

**PUT** — `{ "reward_id": "...", ...fields }` → 200  
**DELETE** — `?reward_id=...` → 200

---

### GET /reward/redeem.php

Get the authenticated member's redemption history.

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "Redemption history",
  "data": [
    {
      "redemption_id": "rdm6abc",
      "reward_id": "reward6abc",
      "reward_name": "Free Coffee",
      "point_cost": 500,
      "image_url": "...",
      "points_used": 500,
      "status": "pending",
      "redemption_code": "ABC12345",
      "claimed_at": null,
      "expired_at": null,
      "notes": "Coupon valid today",
      "created_at": "2026-06-24 10:30:00"
    }
  ],
  "meta": null,
  "error": null
}
```

---

### POST /reward/redeem.php

Redeem a reward using member points. The redemption consumes exactly the reward's `point_cost` (10 for a free drink). A rejected or expired redemption gives the points back. Points have no expiry date.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "reward_id": "reward6abc",
  "notes": "Coupon valid today"
}
```

**Response 201:**

```json
{
  "success": true,
  "message": "Redemption created successfully",
  "data": {
    "redemption_id": "rdm6abc",
    "redemption_code": "ABC12345",
    "reward_name": "Free Coffee",
    "points_used": 500,
    "new_balance": 1500,
    "status": "pending"
  },
  "meta": null,
  "error": null
}
```

---

### PUT /reward/redeem.php

Update redemption status.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "redemption_id": "rdm6abc",
  "status": "claimed"
}
```

| `status` value | Description |
|----------------|-------------|
| `approved` | Admin approved the redemption |
| `rejected` | Admin rejected the redemption |
| `claimed` | Member used the reward |
| `expired` | Redemption expired |

**Response 200**

---

### GET /reward/points.php

Get the authenticated user's point balance and recent ledger.

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "User points",
  "data": {
    "user_id": "usr_abc123",
    "company_id": "company6abc123",
    "balance": 2000,
    "ledger": [
      {
        "ledger_id": "ledger6abc",
        "type": "adjustment",
        "points": 500,
        "reference_type": "manual",
        "reference_id": null,
        "notes": "Bonus points from admin",
        "expired_at": null,
        "created_at": "2026-06-20 09:00:00"
      }
    ]
  },
  "meta": null,
  "error": null
}
```

---

### POST /reward/points.php

Manually add or deduct points for a user.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "user_id": "usr_abc123",
  "company_id": "company6abc123",
  "points": 500,
  "notes": "Bonus points for top customer"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `user_id` | string | Yes | Target user's ID |
| `company_id` | string | Yes | Company ID |
| `points` | int | Yes | Points to add (positive) or deduct (negative); cannot be zero |
| `notes` | string | Yes | Reason for adjustment |

**Response 201:**

```json
{
  "success": true,
  "message": "Points added successfully",
  "data": {
    "ledger_id": "ledger6abc",
    "user_id": "usr_abc123",
    "points_added": 500,
    "new_balance": 2500
  },
  "meta": null,
  "error": null
}
```

---

## Voucher

### GET /voucher/voucher.php

Get all vouchers or a single voucher. **No authentication required.**

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `company_id` | string | No | — | Filter by company |
| `voucher_id` | string | No | — | Return single voucher |
| `search` | string | No | — | Search by code or name |
| `page` | int | No | 1 | Page |
| `limit` | int | No | 10 | Items per page |

**Response 200:**

```json
{
  "success": true,
  "message": "Voucher list retrieved successfully",
  "data": {
    "data": [
      {
        "voucher_id": "voucher6abc",
        "voucher_code": "DISKON20",
        "voucher_name": "Diskon 20%",
        "discount_type": "percentage",
        "discount_value": 20,
        "min_transaction": 50000,
        "max_discount": 20000,
        "usage_type": "multi_use",
        "max_total_usage": 100,
        "start_date": "2026-06-01",
        "end_date": "2026-06-30",
        "is_active": 1,
        "company_id": "company6abc123",
        "created_by": "admin001",
        "created_at": "2026-05-30 09:00:00"
      }
    ],
    "pagination": { "current_page": 1, "limit": 10, "total_data": 3, "total_page": 1 }
  },
  "meta": { "pagination": {"current_page": 1, "limit": 10, "total_data": 3, "total_page": 1} },
  "error": null
}
```

---

### POST /voucher/voucher.php

**Auth:** Bearer Token

**Request Body:**

```json
{
  "voucher_code": "DISKON20",
  "voucher_name": "Diskon 20%",
  "discount_type": "percentage",
  "discount_value": 20,
  "min_transaction": 50000,
  "max_discount": 20000,
  "usage_type": "multi_use",
  "max_total_usage": 100,
  "start_date": "2026-06-01",
  "end_date": "2026-06-30",
  "is_active": 1
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `voucher_code` | string | Yes | Unique voucher code |
| `voucher_name` | string | Yes | Display name |
| `discount_type` | string | Yes | `nominal` or `percentage` |
| `discount_value` | int | Yes | Discount amount; max 100 if `percentage` |
| `min_transaction` | int | No | Minimum transaction to apply voucher |
| `max_discount` | int | No | Maximum discount cap (for percentage type) |
| `usage_type` | string | Yes | `one_time` or `multi_use` |
| `max_total_usage` | int | No | Total usage limit |
| `start_date` | date | Yes | `YYYY-MM-DD` |
| `end_date` | date | Yes | `YYYY-MM-DD` |
| `is_active` | int | Yes | `0` or `1` |

**Response 201:**

```json
{
  "success": true,
  "message": "Voucher created successfully",
  "data": { "voucher_id": "voucher6abc" },
  "meta": null,
  "error": null
}
```

**PUT** — `{ "voucher_id": "...", ...updatable fields }` → 200  
**DELETE** — `?voucher_id=...` → 200

---

## Promo

Configurable, automatic discounts. A promo is a per-company rule of the form **"every `buy_quantity` eligible items earn `discount_amount` rupiah off"**, limited by day, menu/category, price and outlet type. Apply it from the POS with `apply_promo` on [`POST /transaction/index.php`](#post-transactionindexphp); preview it live with [`POST /promo/check.php`](#post-promocheckphp).

**Setup:** run `promo/promo_migration.sql` once per schema (`raki_dev` first, then `raki`).

### How a promo is evaluated

| Dimension | Field | Meaning when empty |
|-----------|-------|--------------------|
| Day | `days_of_week` (1 = Monday … 7 = Sunday) | any day |
| Outlet type | `outlet_types` (the cashier's role name, e.g. `Outlet`) | any role |
| Menu | `category_ids` **or** `menu_ids` (an item in either qualifies) | every single menu |
| Exclusion | `exclude_menu_ids` (never eligible, wins over the above) | none |
| Item price | `min_item_price` / `max_item_price` (inclusive, on the line's `unit_price`) | not checked |
| Cart value | `min_eligible_subtotal` (value of the eligible lines) | not checked |
| Cap | `max_applications` (max times the rule fires per transaction) | unlimited |

- Applications = `floor(eligible quantity / buy_quantity)`, capped by `max_applications`. Discount = applications × `discount_amount`, never more than the eligible items' value. The discount is spread over the eligible lines in proportion to their value.
- Package (`package_id`) lines are never eligible and never discounted.
- Days are judged on the sale's **Jakarta date** (`transaction_date`, default today). The promo applies **only if that date is today** (Jakarta), so a sale can't be back-dated or future-dated onto a promo day; otherwise the sale saves at full price.
- If several promos match, only the one with the largest discount applies (no stacking).
- Outlet type is the cashier's `app_role.role_name` from the JWT (`Outlet`, `Abang`, `Owner`, …).

### GET /promo/promo.php

List (`page`, `limit` ≤ 100, `is_active`, `search`) or fetch one (`?promo_id=`). Any authenticated user; always scoped to the company in the token.

**Response 200 (detail):**

```json
{
  "success": true,
  "message": "Promo detail retrieved successfully",
  "data": {
    "promo_id": "promo6abc",
    "company_id": "company6abc123",
    "promo_name": "Monday Bestie Day",
    "promo_type": "buy_n_nominal_off",
    "buy_quantity": 2,
    "discount_amount": 3000,
    "max_applications": null,
    "min_item_price": null,
    "max_item_price": null,
    "min_eligible_subtotal": null,
    "is_active": 1,
    "days_of_week": [1],
    "category_ids": ["category6907fb386e005"],
    "menu_ids": [],
    "exclude_menu_ids": [],
    "outlet_types": ["Outlet"],
    "created_by": "owner1",
    "created_at": "2026-09-21 09:00:00",
    "updated_by": null,
    "updated_at": null
  },
  "meta": null,
  "error": null
}
```

The list response is `{ "data": [ ...promos ], "pagination": { "total", "page", "limit", "total_pages" } }`.

### POST /promo/promo.php

**Auth:** Bearer Token, role `Owner` (own company only; other roles get `403`).

Monday Bestie Day — buy 2 non-coffee drinks, Rp 3.000 off, Mondays, Outlet cashiers only:

```json
{
  "promo_name": "Monday Bestie Day",
  "buy_quantity": 2,
  "discount_amount": 3000,
  "days_of_week": [1],
  "category_ids": ["category6907fb386e005"],
  "outlet_types": ["Outlet"]
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `promo_name` | string | Yes | Max 255 chars |
| `buy_quantity` | int | Yes | ≥ 1 |
| `discount_amount` | int | Yes | Rupiah off per application, ≥ 1 |
| `max_applications` | int\|null | No | ≥ 1; omit/null = unlimited. Set it to protect against several customers' cups being entered as one transaction |
| `min_item_price`, `max_item_price`, `min_eligible_subtotal` | int\|null | No | ≥ 0; `min_item_price` ≤ `max_item_price` |
| `is_active` | 0/1 | No | Default 1 |
| `days_of_week`, `category_ids`, `menu_ids`, `exclude_menu_ids`, `outlet_types` | string[] | No | Ids must exist; `outlet_types` are RAKI role names (case-insensitive, stored as the exact role name). An unknown value lists the valid ones in the error |

**Response 201:** the created promo (same shape as the detail above).

### PUT /promo/promo.php

**Auth:** Owner. Send `promo_id` plus any fields to change. A `null` clears a nullable field; a condition array that is present **replaces** that dimension (`[]` clears it); absent fields are untouched. Returns the updated promo.

### DELETE /promo/promo.php?promo_id=…

**Auth:** Owner. Removes the promo. Sales it already discounted keep their `transaction_promo` history (with a name snapshot). Use `is_active: 0` to switch a promo off instead.

### POST /promo/check.php

Stateless, read-only preview for the POS. Call it whenever the cart changes: the discount is calculated automatically, and it tells the cashier how many more items unlock it. It runs the same evaluation as `POST /transaction/index.php` with `apply_promo`, so the numbers match what gets saved.

**Auth:** Bearer Token (any role; `company_id` from the body, else the token — same rule as creating a transaction).

**Request Body:**

```json
{
  "company_id": "company6abc123",
  "transaction_date": "2026-09-21",
  "items": [
    { "menu_id": "menu6a541a7dd8d63", "quantity": 1, "unit_price": 16000 },
    { "menu_id": "menu6a157d58bfa89", "quantity": 1, "unit_price": 15000 }
  ]
}
```

`transaction_date` is optional (default today).

**Response 200:**

```json
{
  "success": true,
  "message": "Promo check",
  "data": {
    "eligible": true,
    "sale_date": "2026-09-21",
    "subtotal": 31000,
    "discount_amount": 3000,
    "total": 28000,
    "applied": {
      "promo_id": "promo6abc",
      "promo_name": "Monday Bestie Day",
      "promo_type": "buy_n_nominal_off",
      "applications": 1,
      "cap_reached": false,
      "discount_amount": 3000,
      "next_reward": { "items_needed": 2, "discount_amount": 3000 }
    },
    "lines": [
      { "index": 0, "menu_id": "menu6a541a7dd8d63", "package_id": null, "quantity": 1, "unit_price": 16000, "subtotal": 16000, "discount_amount": 1549, "net_subtotal": 14451 },
      { "index": 1, "menu_id": "menu6a157d58bfa89", "package_id": null, "quantity": 1, "unit_price": 15000, "subtotal": 15000, "discount_amount": 1451, "net_subtotal": 13549 }
    ],
    "evaluations": [
      { "promo_id": "promo6abc", "promo_name": "Monday Bestie Day", "applicable": true, "reason": null, "message": null, "eligible_quantity": 2, "applications": 1, "cap_reached": false, "discount_amount": 3000, "next_reward": { "items_needed": 2, "discount_amount": 3000 } }
    ]
  },
  "meta": null,
  "error": null
}
```

`evaluations` has one entry per active promo. When one doesn't apply, `reason` says why and `next_reward` (when relevant) says what is missing, e.g. one eligible drink in the cart gives `"reason": "need_more_items"` with `"next_reward": { "items_needed": 1, "discount_amount": 3000 }`.

| `reason` | Meaning |
|----------|---------|
| `sale_date_not_today` | `transaction_date` is not today (Jakarta) or is not a valid date |
| `day_not_allowed` | Not one of the promo's `days_of_week` |
| `outlet_type_not_allowed` | The cashier's role is not in `outlet_types` |
| `no_eligible_items` | Nothing in the cart matches the promo's menu/price rules |
| `need_more_items` | Fewer than `buy_quantity` eligible items |
| `below_min_subtotal` | Eligible items are worth less than `min_eligible_subtotal` |
| `nothing_to_discount` | The eligible items have no value to discount |

Always `200` for a valid cart, whether or not a promo applies. `422` for an invalid cart (empty, missing `quantity`/`unit_price`, non-positive quantity).

---

## Member

### GET /member/profile.php

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "Member profile",
  "data": {
    "username": "628123456789",
    "display_name": "Budi Santoso",
    "phone_number": "628123456789",
    "email": "budi@example.com",
    "language": "id",
    "profile_completion_pct": 75,
    "support_wa_number": "6285121951466"
  },
  "meta": null,
  "error": null
}
```

---

### GET /member/card.php

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "Member card",
  "data": {
    "member_id": "mbr_abc123",
    "display_name": "Budi Santoso",
    "points": 2000,
    "valid_until": "2027-06-24",
    "recent_points_delta": 50,
    "redeemable_count": 3
  },
  "meta": null,
  "error": null
}
```

---

### GET /member/points-history.php

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `page` | int | No | 1 | Page |
| `limit` | int | No | 20 | Items per page (max 100) |
| `type` | string | No | — | `earn`, `redeem`, or `adjustment` |

**Response 200:**

```json
{
  "success": true,
  "message": "Points history",
  "data": {
    "data": [
      {
        "id": "ledger6abc",
        "description": "Pembelian Kopi Susu",
        "points": 50,
        "type": "earn",
        "created_at": "2026-06-24 10:30:00"
      }
    ],
    "pagination": {
      "current_page": 1,
      "limit": 20,
      "total_data": 45,
      "total_page": 3
    }
  },
  "meta": { "pagination": {"current_page": 1, "limit": 20, "total_data": 45, "total_page": 3} },
  "error": null
}
```

---

## Bonus Schema

### GET /bonus/schema.php

**Auth:** Bearer Token

**Query Parameters:** `schema_id`, `params`, `page` (default 1), `limit` (default 10)

**Response 200:**

```json
{
  "success": true,
  "message": "Schema found",
  "data": {
    "data": [
      {
        "schema_id": "schema001",
        "schema_name": "Tier 1",
        "frequency": "weekly",
        "qty": 50,
        "bonus_nominal": 100000,
        "is_active": 1
      }
    ],
    "pagination": { "total": 3, "page": 1, "limit": 10, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 3, "page": 1, "limit": 10, "total_pages": 1} },
  "error": null
}
```

---

### POST /bonus/schema.php

**Auth:** Bearer Token

**Request Body:**

```json
{
  "schema_name": "Tier 1",
  "frequency": "weekly",
  "qty": 50,
  "bonus_nominal": 100000
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `schema_name` | string | Yes | Schema display name |
| `frequency` | string | Yes | e.g. `weekly` |
| `qty` | int | Yes | Minimum cup quantity (≥ 1) |
| `bonus_nominal` | int | Yes | Bonus amount in IDR (≥ 1) |

**Response 201**

**PUT** — `{ "schema_id": "...", ...fields }` → 200  
**DELETE** — `?schema_id=...` → 200

---

## Driver (Abang)

### GET /abang/bonus.php

Get the weekly bonus summary for all drivers under a company.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `company_id` | string | No | from token | Override company |
| `start` | date | No | this Monday | Week start (`YYYY-MM-DD`) |
| `end` | date | No | this Sunday | Week end (`YYYY-MM-DD`) |

**Response 200:**

```json
{
  "success": true,
  "message": "Driver bonus summary",
  "data": {
    "period": { "start": "2026-06-22", "end": "2026-06-28" },
    "total_drivers": 3,
    "drivers": [
      {
        "username": "driver001",
        "first_name": "Budi",
        "current_total_item": 100,
        "total_bonus_nominal": 200000,
        "current_bonus": {
          "schema_id": "schema002",
          "schema_name": "Tier 2",
          "achieved_qty": 100,
          "bonus_nominal": 200000
        },
        "next_target": {
          "schema_id": "schema003",
          "schema_name": "Tier 3",
          "target_qty": 150,
          "bonus_nominal": 300000,
          "remaining_item": 50,
          "progress_percentage": 66
        }
      }
    ]
  },
  "meta": null,
  "error": null
}
```

---

### GET /abang/status.php

Get online/offline status + last-seen for every driver belonging to the requesting owner's company. "Online" means the driver currently has a `work_session` with `status = 'active'`.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `company_id` | string | No | from token | Override company |

**Response 200:**

```json
{
  "success": true,
  "message": "Driver status fetched",
  "data": {
    "company_id": "company6abc123",
    "total_drivers": 5,
    "online_count": 3,
    "drivers": [
      {
        "username": "driver001",
        "first_name": "Budi",
        "phone_number": "628123456789",
        "status": "online",
        "session_id": "ses_6abc123",
        "last_seen": "2026-06-24 08:00:00"
      },
      {
        "username": "driver002",
        "first_name": "Andi",
        "phone_number": "628987654321",
        "status": "offline",
        "session_id": "ses_6abc456",
        "last_seen": "2026-06-23 17:45:00"
      }
    ]
  },
  "meta": null,
  "error": null
}
```

For an online driver, `last_seen` is when their current session started. For an offline driver, it's when their most recent session ended (or started, if it was never closed). Drivers with no session history yet have `session_id`/`last_seen` as `null`. Results are sorted online-first.

For richer session detail (stock levels, payments taken so far) for currently-active drivers only, see `GET /session/active-drivers.php` in the [Session](#session) section.

---

## Supply

### GET /supply/supplier.php

**Auth:** Bearer Token

**Query Parameters:** `supplier_id`, `params`, `page` (default 1), `limit` (default 10)

**Response 200:**

```json
{
  "success": true,
  "message": "Supplier found",
  "data": {
    "data": [
      {
        "supplier_id": "sup6abc",
        "supplier_name": "PT Susu Segar",
        "contact_person": "Andi",
        "company_id": "company6abc123",
        "phone": "628111222333",
        "email": "andi@sususegar.com",
        "address": "Jl. Raya No.1, Jakarta",
        "is_active": 1
      }
    ],
    "pagination": { "total": 5, "page": 1, "limit": 10, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 5, "page": 1, "limit": 10, "total_pages": 1} },
  "error": null
}
```

**Catatan:** `company_id` tidak dikirim di body; server memakai company dari token. `POST`/`PUT`/`DELETE` hanya untuk Owner atau Mitra (`requireManager`); daftar kosong → 404 `empty_list`.

**POST Request Body:**

```json
{
  "supplier_name": "PT Susu Segar",
  "contact_person": "Andi",
  "phone": "628111222333",
  "email": "andi@sususegar.com",
  "address": "Jl. Raya No.1, Jakarta",
  "is_active": true
}
```

**PUT** — `{ "supplier_id": "...", ...fields }` → 200  
**DELETE** — `?supplier_id=...` → 200

---

### GET /supply/order.php

Get supply orders, optionally filtered.

**Auth:** Bearer Token

**Query Parameters:**

| Parameter | Type | Required | Default | Description |
|-----------|------|----------|---------|-------------|
| `supply_order_id` | string | No | — | Return single order with items |
| `from_company_id` | string | No | — | Filter by requesting company |
| `to_company_id` | string | No | — | Filter by receiving company |
| `status` | string | No | — | Filter by status |
| `company_id` | string | No | — | Alias for `to_company_id` |
| `page` | int | No | 1 | Page |
| `limit` | int | No | 10 | Items per page |

**Response 200 (list):**

```json
{
  "success": true,
  "message": "Success",
  "data": {
    "data": [
      {
        "supply_order_id": "so_6abc",
        "order_code": "SO20260624143012001",
        "from_company_id": "company6abc",
        "company_name": "Raki Coffee Sudirman",
        "to_company_id": "company_pusat",
        "status": "pending",
        "notes": "Urgent order",
        "requested_at": "2026-06-24 14:30:12",
        "approved_at": null,
        "completed_at": null,
        "total_amount": 500000
      }
    ],
    "pagination": { "total": 12, "page": 1, "limit": 10, "total_pages": 2 }
  },
  "meta": { "pagination": {"total": 12, "page": 1, "limit": 10, "total_pages": 2} },
  "error": null
}
```

**Response 200 (single with `supply_order_id`):**

```json
{
  "success": true,
  "message": "Success",
  "data": {
    "order": { "supply_order_id": "so_6abc", "status": "pending", "total_amount": 500000 },
    "items": [
      {
        "ingredient_id": "ingredients6abc",
        "ingredient_name": "Susu Full Cream",
        "category_name": "Dairy",
        "qty": 10,
        "unit_price": 50000,
        "subtotal": 500000
      }
    ]
  },
  "meta": null,
  "error": null
}
```

---

### POST /supply/order.php

Create a new supply order. Triggers a WhatsApp notification to the receiving company's PIC.

`items[].qty` is a number or a decimal string `"2.5"`, > 0, at most 3 decimals (D2-025). Whole-unit bahan (pcs, buah, botol, pack, dus, sachet, lembar, gelas, cup, porsi) take whole numbers only. Response quantities are numbers.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "from_company_id": "company6abc123",
  "to_company_id": "company_pusat",
  "total_amount": 500000,
  "notes": "Urgent order",
  "items": [
    { "ingredient_id": "ingredients6abc", "qty": 10, "unit_price": 50000 }
  ]
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `from_company_id` | string | Yes | Requesting company ID |
| `to_company_id` | string | Yes | Receiving company ID |
| `total_amount` | int | Yes (diabaikan) | Wajib ada demi kompatibilitas, tetapi server **menimpanya**: total dihitung dari harga katalog × qty |
| `items` | array | Yes | Array of `{ ingredient_id, qty, unit_price }`. `unit_price` wajib ada tetapi **ditimpa** harga katalog; bahan tanpa harga katalog → 422 `no_catalog_price`. `to_company_id` harus pusat (422 `invalid_destination`) |
| `notes` | string | No | Notes for the order |

**Response 201:**

```json
{
  "success": true,
  "message": "Supply order created successfully",
  "data": {
    "supply_order_id": "so_6abc",
    "order_code": "SO20260624143012001"
  },
  "meta": null,
  "error": null
}
```

---

### PUT /supply/order.php

Update supply order status and optionally add shipping information.

**Auth:** Bearer Token. Alur status: `pending → approved\|rejected\|cancelled`, `approved → processing\|cancelled`, `processing → shipped\|cancelled`, `shipped → completed`. Hanya pusat yang boleh semua perubahan; outlet pemesan hanya boleh menyelesaikan (`completed`) order `shipped` miliknya dan membatalkan (`cancelled`) order miliknya selama `pending` atau `approved` (belum diproses). `pending → cancelled` hanya untuk outlet; pusat memakai `rejected`. Perpindahan yang tidak sah → **409** `invalid_transition` (`details.from` = status sekarang); status sudah berubah oleh orang lain → **409** `status_changed`. `reason` (maks 500 karakter) wajib untuk `rejected` dan `cancelled` (422) dan dicatat di riwayat order.

**Request Body:**

```json
{
  "supply_order_id": "so_6abc",
  "status": "shipped",
  "shipping_cost": 50000,
  "shipping_awb": "JNE001234567",
  "shipping": "JNE"
}
```

| Field | Type | Required | Description |
|-------|------|----------|-------------|
| `supply_order_id` | string | Yes | Order ID |
| `status` | string | Yes | `pending`, `approved`, `rejected`, `processing`, `shipped`, `completed`, `cancelled` |
| `shipping_cost` | int | Conditional | Required when `status=shipped` |
| `shipping_awb` | string | No | Airway bill number |
| `shipping` | string | No | Shipping company name |

**Response 200:**

```json
{
  "success": true,
  "message": "Status updated successfully",
  "data": {
    "supply_order_id": "so_6abc",
    "status": "shipped",
    "shipping_cost": 50000,
    "shipping_awb": "JNE001234567",
    "shipping": "JNE"
  },
  "meta": null,
  "error": null
}
```

---

### POST /supply/payment_upload.php

Meminta tiket upload bukti pembayaran. File dikirim **langsung ke object storage** (R2) lewat presigned URL, tidak lewat server API.

**Auth:** Bearer Token, Owner (pusat) saja.

**Request Body:** `{ "content_type": "image/jpeg|image/png|image/webp", "size": 183204 }` (`size` dalam byte, maks `IMAGE_MAX_BYTES`).

**Response 200:** `{ "upload_url": "https://…r2…?X-Amz-…", "method": "PUT", "headers": { "Content-Type": "image/jpeg" }, "proof_key": "raki/supply-payment/2026-12/<hex>.jpg", "expires_in": 600 }`

Klien lalu `PUT` file ke `upload_url` dengan header `Content-Type` yang sama persis, lalu mengirim `proof_key` ke `POST /supply/payment.php`. Bucket harus punya aturan CORS yang mengizinkan `PUT` dengan header `Content-Type` dari origin dashboard.

---

### POST /supply/payment.php

Mencatat pembayaran order supply Mitra yang sudah diterima (cicilan boleh; melebihi sisa tagihan ditolak 409 `over_payment`).

**Auth:** Bearer Token, Owner (pusat) saja.

**Request Body:** `{ "supply_order_id", "amount", "paid_on": "YYYY-MM-DD", "method": "tunai|transfer", "proof_key"? }`

`proof_key` dari `payment_upload.php`. Server memeriksa objeknya ada, ukuran dan tipenya sesuai (objek yang tidak sesuai dihapus), dan belum dipakai pembayaran lain (409 `proof_used`). Bentuk lama (multipart dengan field `proof`) masih diterima tetapi file melewati server.

**Response 201:** `{ "payment_id", "remaining" }`

Bukti bersifat privat: `proof_url` pada `GET /supply/order.php` berupa presigned URL berumur 15 menit, dan `media.php` tidak melayani folder `supply-payment`. Ambil ulang order untuk mendapat link baru.

---

## Settings

### /settings/uom.php

Manage units of measurement (UOM).

**Auth:** `GET` publik; `POST`/`PUT`/`DELETE` butuh Bearer Token dan peran menu manager (Owner).

**GET Query Parameters:** `uom_id`, `params`, `page` (default 1), `limit` (default 10)

**GET Response 200:**

```json
{
  "success": true,
  "message": "UOM found",
  "data": {
    "data": [
      { "uom_id": "uom6abc", "uom_name": "Liter" }
    ],
    "pagination": { "total": 5, "page": 1, "limit": 10, "total_pages": 1 }
  },
  "meta": { "pagination": {"total": 5, "page": 1, "limit": 10, "total_pages": 1} },
  "error": null
}
```

**POST** — `{ "uom_name": "Liter" }` → 201  
**PUT** — `{ "uom_id": "...", "uom_name": "..." }` → 200  
**DELETE** — `?uom_id=...` → 200

---

## Notification

### GET /notification/notification.php

Trigger the weekly WhatsApp recap. Normally invoked by the server's cron (CLI) every Saturday at 23:00 WIB. Pass `?debug=1` to bypass the time guard during development.

**Auth:** None

**Query Parameters:**

| Parameter | Type | Required | Description |
|-----------|------|----------|-------------|
| `company_id` | string | No | Send only to this company |
| `debug` | int | No | `1` to bypass time restriction |

**Response 200:**

```json
{
  "success": true,
  "message": "WhatsApp recap processed. Check per-company results.",
  "data": {
    "results": [
    {
      "company_id": "company6abc123",
      "company_name": "Raki Coffee Sudirman",
      "pic_contact": "628111222333",
      "success": true,
      "whatsapp": { "success": true, "httpCode": 200 }
    }
  ]
  },
  "meta": null,
  "error": null
}
```

---

### GET /notification/settings.php

Get the notification preferences for the authenticated user.

**Auth:** Bearer Token

**Response 200:**

```json
{
  "success": true,
  "message": "Notification settings",
  "data": { "general_notif": true },
  "meta": null,
  "error": null
}
```

---

### POST /notification/settings.php

Update notification preferences.

**Auth:** Bearer Token

**Request Body:**

```json
{
  "general_notif": false
}
```

**Response 200:**

```json
{
  "success": true,
  "message": "Notification settings updated",
  "data": { "general_notif": false },
  "meta": null,
  "error": null
}
```

---

## Endpoint Tambahan

Referensi ringkas untuk endpoint yang belum punya bagian sendiri di atas. Semua memakai envelope standar dan `Authorization: Bearer <token>` kecuali disebut lain. "Manager" = Owner atau Mitra (`requireManager`); `company_id` selalu diperiksa terhadap outlet milik pemanggil. Daftar kosong dijawab **404** dengan `data.reason = "empty_list"` (lihat Error Responses). Rincian field ada di komentar kepala tiap file.

### Account

| Endpoint | Auth | Fungsi |
|---|---|---|
| `POST /account/refresh.php` | Bearer (boleh sudah kedaluwarsa, maks 30 hari) | Menukar token menjadi token baru 8 jam. Respons `{ token, expires_in, user: { iat, exp, username, company_id, role } }`. Rincian: `docs/SESSION_REFRESH.md`. |
| `POST /account/logout.php` | Bearer atau cookie sesi (boleh sudah kedaluwarsa) | Mencabut sesi ini di server: token ini dan token hasil refresh-nya ditolak (401 `reason = revoked`). Perangkat lain tidak terpengaruh. Respons `{ revoked }`; `false` bila migrasi 027 belum diterapkan. |
| Cookie sesi | semua endpoint ber-auth | Dengan header `X-Raki-Auth: cookie`, login/refresh menaruh token di cookie `HttpOnly` (tanpa `token` di body) dan cookie itu diterima sebagai pengganti `Authorization`. Lihat `docs/SESSION_REFRESH.md`. |
| `POST /account/sso.php` | Publik (assertion dari Movira Core) | Body `{ assertion }`. Mengeluarkan token yang sama dengan `account/login.php` dengan aturan status akun yang sama. |
| `GET /account/cashiers.php?company_id` | Manager | Akun yang melakukan penjualan di outlet: `[{ username, full_name, kind: "outlet"\|"abang", account_status }]` (filter Kasir di Transaksi). |
| `GET\|POST\|PATCH /account/company_code.php` | GET: Owner atau Mitra (outlet sendiri); POST/PATCH: Owner | GET `?company_id` kode saat ini dan statusnya. POST `{ company_id }` membuat kode baru, kode lama langsung tidak berlaku. PATCH `{ company_id, is_active }` menyala/matikan kode. |

### Abang

| Endpoint | Auth | Fungsi |
|---|---|---|
| `PUT /abang/index.php` | Manager | Body `{ username, company_id, full_name?, new_username?, phone_number? }`. Ganti username memindahkan semua referensi (`ACCOUNT_USERNAME_COLUMNS`) dan membuat token lama ditolak (401). |
| `PATCH /abang/index.php` | Manager | Body `{ username, company_id, action: "deactivate"\|"activate" }`. Menonaktifkan juga menutup sesi kerja yang terbuka; token abang ditolak dengan `reason: "inactive"`. |
| `GET /abang/locations.php?company_id` | Manager | Posisi terakhir tiap abang dengan sesi terbuka: `[{ username, latitude, longitude, updated_at }]`. Diambil dari transaksi terakhir sesi yang membawa koordinat. |
| `GET /session/history.php?username&start_date&end_date` | Manager | Sesi kerja lampau satu abang: `[{ started_at, ended_at, cash_end, menus: [{ menu_name, thumb_url, qty_start, qty_sold, qty_left }] }]`. |

### Bonus

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET /bonus/payout.php?company_id&start&end` | Manager | Bonus mingguan yang sudah dibayar: `[{ username, week_start, amount, paid_on, paid_by }]` untuk minggu yang mulai di `[start, end]`. |
| `POST /bonus/payout.php` | Manager | Body `{ company_id, paid_on, items: [{ username, week_start, amount? }] }`. `week_start` = Senin minggu bonus (Senin–Sabtu). Nominal selalu dihitung server dari penjualan minggu itu dan tier bonus; `amount` opsional dan ditolak bila berbeda. Minggu belum selesai atau bonus Rp 0 ditolak. |
| `DELETE /bonus/payout.php?company_id&username&week_start` | Manager | Membatalkan payout yang salah. |

### Dashboard

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET /dashboard/company.php` | Owner | Semua outlet dengan penanda `is_mitra`. |
| `GET /dashboard/hourly.php?company_id&date` | Manager | Cup per jam untuk tanggal itu dan hari yang sama pekan lalu: `[{ hour, cups_today, cups_compare }]` untuk jam 0–23 (Jam Ramai). |
| `GET /dashboard/forecast.php?company_id&date` | Manager | Prediksi produksi (default besok): rata-rata cup per menu pada hari yang sama dalam 4 pekan terakhir. `{ total_cups, last_week_same_day, menus: [{ menu_name, cups, change }] }`. |
| `GET /dashboard/weekly_report.php?company_id&start_date&end_date` | Bearer | Data laporan mingguan. Tanpa `company_id` (semua outlet) hanya Owner. |

### Voucher dan diskon

| Endpoint | Auth | Fungsi |
|---|---|---|
| `POST /voucher/check.php` | Bearer | Pratinjau tanpa menulis apa pun untuk POS. Body `{ company_id?, code, channel: "outlet"\|"abang", items: [{ menu_id\|package_id, quantity, unit_price }], transaction_date? }` → `{ valid, reason, voucher_name, discount_amount, total_amount, min_subtotal? }`. Promo dihitung dulu (voucher bisa digabung promo). Pemakaian dicatat oleh `POST /transaction/index.php`. |
| `GET /voucher/codes.php?voucher_id` | Manager | Kode dalam satu batch voucher unik: `[{ code, used_at, used_by, total_amount }]`. |
| `GET /discount/usage.php?kind=voucher\|promo&id` | Manager | Pemakaian: `{ per_day, per_outlet, per_channel: { outlet, abang }, recent }`. Channel = peran kasir (Abang → abang, lainnya → outlet). |

### Menu

| Endpoint | Auth | Fungsi |
|---|---|---|
| `PUT /menu/category_order.php` | Menu manager | Body `{ category_ids: [...] }`: urutan penuh kategori (dipakai juga tab POS). |

### Setoran

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET /setoran/day.php?company_id&date` | Manager | Setoran satu hari: `{ done, cash[], qris{}, edc{} }`. Uang yang diharapkan dari penjualan; yang disetor dari `work_session.cash_end`, file settlement, dan alasan yang diketik. |
| `PATCH /setoran/day.php` | Manager | Body `{ company_id, date, action: "finish"\|"reopen" }`. |
| `PATCH /setoran/cash.php` | Manager | Body `{ company_id, date, point_id, reason }`: alasan selisih kas. |
| `PATCH /setoran/qris.php` | Manager | Body `{ company_id, date, typed_total }` (total QRIS dari mutasi bank, `null` menghapus) atau `{ company_id, transaction_id, status: "received"\|"problem"\|"open" }` untuk penjualan QRIS yang belum cocok. |
| `POST /setoran/settlement.php` | Manager | Multipart `{ company_id, date, kind: "qris"\|"edc", file }`. CSV (koma/titik koma) atau .xlsx dengan kolom nominal dan opsional jam; `day.php` mencocokkannya dengan penjualan lewat nominal + jam. |

### Keuangan

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET\|POST\|PUT\|DELETE /finance/expense.php` | Owner (outlet sendiri + `pusat`) atau Mitra (outlet sendiri) | Biaya manual. GET `?start_date&end_date`. POST `{ company_id, category, amount, expense_date, note?, repeat_monthly? }`. PUT `{ expense_id, category, amount, expense_date, note, scope: "this"\|"forward" }`. DELETE `?expense_id&scope`. Biaya berulang adalah aturan yang dijadikan satu baris per bulan saat dibaca. |
| `PUT /finance/royalty.php` | Owner | Aturan royalti Mitra `{ company_id, type: "pct"\|"fix"\|"both", percent, fixed, effective_from? }`. Aturan berupa riwayat; berlaku mulai `effective_from` (tanggal 1), default bulan depan, tidak mengubah bulan lampau. Tanggal di/sebelum bulan yang sudah punya pembayaran → 409 `period_locked`. |
| `POST /finance/royalty_payment.php` | Owner | `{ company_id, month: "YYYY-MM", amount, paid_on, method: "tunai"\|"transfer" }`. Cicilan boleh; melebihi sisa → 409 `over_payment`. |
| `DELETE /finance/royalty_payment.php?payment_id` | Akses ke outlet itu | Membatalkan (void) pembayaran; baris tetap ada dengan `voided_at/voided_by` dan diabaikan semua jumlah. |
| `POST\|DELETE /finance/klop.php` | Owner | Tautan satu arah RAKI → Klop. POST menjawab 503 sampai alur login Klop ada; DELETE memutus tautan yang tersimpan. |

### Supply

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET /supply/stock.php?company_id` | Pusat atau staf outlet itu | `{ last_count_at, items: [{ ingredient_id, counted_qty, received_since }] }`; `received_since` = qty order supply selesai setelah hitung terakhir. Qty berupa angka dengan maks 3 desimal (D2-025). |
| `POST /supply/stock.php` | Pusat atau staf outlet itu | `{ company_id, items: [{ ingredient_id, qty }] }`: menyimpan hitungan stok yang menjadi titik awal baru. `qty` boleh angka atau string desimal dengan titik, maks 3 desimal, tidak negatif (mis. `"2.5"` kg). Bahan satuan utuh (pcs, buah, botol, pack, dus, sachet, lembar, gelas, cup, porsi) hanya menerima bilangan bulat. |

### Settings

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET /settings/target.php?company_id` | Owner atau Mitra (outlet sendiri) | `{ daily_target, monthly_target }` (`null` = belum diatur). |
| `PUT /settings/target.php` | Owner | `{ company_id, daily_target, monthly_target }`; 0 atau `null` menghapus target. |
| `GET /settings/wa-recap.php?company_id` | Manager | `{ enabled, send_time: "HH:MM", destination, last_sent_date }`. |
| `PUT /settings/wa-recap.php` | Manager | `{ company_id, enabled, send_time, destination? }`; `destination` kosong = kontak PIC outlet. |
| `POST /settings/wa-recap.php?action=send` | Manager | `{ company_id, date? }`: kirim rekap sekarang (default hari ini). |

### Notifikasi dan cron

| Endpoint | Auth | Fungsi |
|---|---|---|
| `GET /notification/feed.php?page&limit&unread=1` | Bearer | Lonceng notifikasi: `{ unread_count, items: [{ id, type, title, body, read, created_at, resource_type, resource_id, company_id }], pagination }`. `limit` maks 15; `?before=<created_at>` tetap bisa sebagai kursor. |
| `PATCH /notification/feed.php` | Bearer | `{ ids: [...] }` atau `{ all: true }`: tandai terbaca (status per user). |
| `POST /notification/weekly_report_email.php` | Owner | Kirim laporan mingguan lewat email: `{ company_id, start_date, end_date, to, recipient_name }`. `GET ?mode=data\|preview` untuk debug/pratinjau. |
| `notification/daily_summary.php`, `notification/outlet_daily_recap.php`, `notification/wa_recap_cron.php`, `notification/weekly_report_cron.php` | Cron (`requireCronSecret`) | Dijalankan dari CLI oleh scheduler. Lewat HTTP hanya bila `CRON_HTTP_ENABLED=1` dengan header `X-Cron-Secret`. Pengiriman diklaim di tabel `cron_run`, jadi panggilan ulang di periode yang sama tidak mengirim dobel. `wa_recap_cron` dipanggil tiap ~5 menit. |

---

## Error Responses

Every endpoint (except the CLI cron scripts, see the note at the top) answers errors with the same envelope:

```json
{
  "success": false,
  "message": "Human-readable error description",
  "data": null,
  "meta": null,
  "error": {
    "code": "ERR_COMMON_001",
    "message": "Human-readable error description",
    "http_status": 422,
    "details": {},
    "request_id": "0195f0c2-…"
  }
}
```

`error.code` is stable and listed in `core/ErrorCode.php`; `request_id` equals the `X-Request-ID` header. There is no `400`: every validation failure is `422` (a change from earlier versions, see A1-019). Clients should branch on `error.code`, not on the HTTP status alone.

| HTTP | Meaning | Typical `error.code` |
|------|---------|----------------------|
| `401` | Missing, expired or invalid token / wrong credentials | `ERR_AUTH_003` / `ERR_AUTH_001` |
| `403` | Authenticated but not allowed (role, outlet, or account not approved) | `ERR_COMMON_003` |
| `404` | Resource does not exist | `ERR_COMMON_002` |
| `405` | Method not allowed | `ERR_COMMON_006` |
| `409` | Conflict: duplicate value or invalid state transition | `ERR_COMMON_008` |
| `410` / `413` | Gone / payload too large | `ERR_COMMON_010` / `ERR_COMMON_011` |
| `422` | Validation failure: a missing or malformed parameter (message safe to show), or per-field errors in `error.details.fields`. Also wrong/expired OTP | `ERR_COMMON_001` / `ERR_COMMON_007` / `ERR_AUTH_*` |
| `423` | Resource is locked | `ERR_COMMON_012` |
| `429` | Too many requests (`details.retry_after_seconds`) | `ERR_COMMON_004` |
| `502` | Upstream service (gateway / storage) failed | `ERR_COMMON_013` |
| `500` | Server error | `ERR_COMMON_005` |


---

*Envelope, error table, contoh, dan semua file endpoint disinkronkan dengan kode pada 2026-12-20. `php scripts/check_docs.php --strict` (dijalankan di CI) gagal bila ada file endpoint baru yang belum disebut di sini. Foto disajikan lewat `media.php` (bucket R2 privat); URL contoh di atas hanya bentuknya.*
