# Session refresh (sliding session) — spec

Status: **endpoint sudah dibuat** di [account/refresh.php](../account/refresh.php); client native belum.
Dipakai oleh Capacitor native app (driver/abang, kasir, owner di HP) supaya tidak perlu login ulang tiap 8 jam.

## Masalah

- `POST /account/login.php` (dan `sso.php`) menerbitkan JWT dengan `exp = iat + 8 jam`
  ([account/login.php:87](../account/login.php#L87)).
- Tidak ada refresh token. Setelah 8 jam, request berikutnya kena 401 `ERR_AUTH_003`,
  lalu client mengirim user ke `/login?ended=expired`.
- `PUT /account/profile.php` hanya menerbitkan ulang token saat username berubah, dan
  mempertahankan `exp` lama ([account/profile.php:141](../account/profile.php#L141)). Tidak memperpanjang sesi.

## Keputusan

| Hal | Nilai |
|---|---|
| Masa berlaku access token | tetap **8 jam** (login/sso tidak berubah) |
| Jendela refresh (idle window) | token boleh di-refresh selama `exp` belum lewat **lebih dari 30 hari** |
| Token baru setelah refresh | `exp = now + 8 jam` |
| Cek status akun | tetap `requireActiveAccount()` pada setiap refresh |
| Client yang memakai | native app saja (`isNativeApp()`); web belum berubah |

Artinya: user yang aktif (buka app minimal sekali tiap 30 hari) tidak pernah login ulang.
User yang tidak membuka app lebih dari 30 hari harus login lagi.

## Endpoint baru

### `POST /account/refresh.php`

- Header: `Authorization: Bearer <token>` (token boleh sudah expired, selama masih dalam jendela 30 hari).
- Body: kosong.

**Alur di server**

1. Ambil Bearer token; kalau tidak ada → `401 ERR_AUTH_002`.
2. Verifikasi signature HS256 dengan `JWT_SECRET`, **tanpa** cek `exp` lalu cek manual:
   - `exp + 30 hari < now` → `401 ERR_AUTH_003` (sesi sudah terlalu lama idle).
   - Signature tidak valid → `401 ERR_AUTH_003`.
   - Catatan: `firebase/php-jwt` melempar `ExpiredException` saat `exp` lewat. Decode dengan
     `JWT::$leeway` sementara (30 hari) lalu reset, atau decode payload setelah verifikasi signature.
     Jangan ubah `JWT::$leeway` global untuk seluruh request.
3. Baca akun dari `app_user` (by `username` + `app_id`). Tidak ada baris → `401 ERR_AUTH_003`.
   - Nonaktif → `401` dengan `details.reason = "inactive"` (sama seperti `requireActiveAccount()`).
   - `pending` / `rejected` → `401` dengan `details.reason = "blocked"`. Akun ini tidak bisa login,
     jadi juga tidak boleh refresh. (Di luar spec awal, ditambahkan saat implementasi.)
4. Terbitkan token baru. `username`, `company_id`, dan `role` (= `app_role_id`) diambil dari database,
   bukan dari token lama, supaya perubahan role atau outlet ikut berlaku saat refresh. `iat = now`,
   `exp = now + 8 jam`.

**Response 200** (envelope standar, sama dengan login):

```json
{
  "token": "<jwt baru>",
  "expires_in": 1767225600,
  "user": { "iat": 0, "exp": 0, "username": "...", "company_id": "...", "role": "..." }
}
```

**Error**

| HTTP | code | Kapan |
|---|---|---|
| 401 | `ERR_AUTH_002` | Header Authorization tidak ada |
| 401 | `ERR_AUTH_003` | Signature salah, atau sudah lewat 30 hari sejak `exp` |
| 401 | `ERR_AUTH_002` + `details.reason = "inactive"` | Akun dinonaktifkan |
| 401 | `ERR_AUTH_002` + `details.reason = "blocked"` | Akun `pending` atau `rejected` |
| 405 | `Method Not Allowed` | Selain POST |

## Perilaku client (dashboard, native only)

- Saat app dibuka atau kembali ke foreground, dan setiap kali `exp` tinggal kurang dari 1 jam:
  panggil `POST /account/refresh.php`, simpan token baru ke `localStorage` (`token`).
- Walaupun token lokal sudah lewat `exp`, native tetap mencoba refresh dulu sebelum
  mengarahkan ke `/login`. Jadi `isTokenExpired` / `checkAuthOrRedirect` di
  `src/lib/auth/auth.ts` hanya memutuskan redirect setelah refresh gagal.
- Refresh gagal dengan `ERR_AUTH_003` atau `reason = "inactive"` → hapus token, arahkan ke
  `/login?ended=expired` atau `?ended=inactive` (perilaku sekarang).
- Refresh gagal karena jaringan → jangan logout; coba lagi nanti.

## Catatan keamanan

- Token yang bocor bisa dipakai sampai 30 hari setelah `exp` terakhir selama user tidak
  pernah refresh. Mitigasi: `requireActiveAccount()` tetap berjalan di setiap request, jadi
  nonaktifkan akun langsung mematikan sesi.
- Tidak ada revoke per perangkat. Kalau nanti dibutuhkan, perlu tabel `session` atau `token_version` di `app_user`.

## Yang belum diputuskan

- Jendela idle 30 hari: cukup, atau perlu lebih pendek untuk kasir?
- Apakah web juga ikut refresh (sekarang tidak).

## Logout (D1-006)

Setiap login punya klaim `sid` yang dipertahankan saat refresh. `POST /account/logout.php` mencatatnya di `session_revoked`
(migrasi 027), sehingga sesi itu tidak bisa dipakai maupun di-refresh lagi. Perangkat lain tetap masuk.

## Cookie sesi (D1-006)

Dashboard (web dan WebView Capacitor) mengirim `X-Raki-Auth: cookie` dan `credentials: include` di setiap request.

- Login dan refresh menaruh token di cookie `raki_session` (`HttpOnly`, `SameSite=Lax`, `Secure` di produksi, path
  `AUTH_COOKIE_PATH`) dan **tidak** mengembalikan `token` di body.
- Cookie hanya dibaca bila header itu ada dan `Origin` (bila dikirim) terdaftar di `CORS_ALLOWED_ORIGINS`. Ini sekaligus
  pelindung CSRF.
- Klien tanpa header memakai `Authorization: Bearer` seperti di atas.
- Token lama di `localStorage` dikirim sekali sebagai Bearer pada refresh pertama, dipindah ke cookie, lalu dihapus.
- Urutan deploy: **API dulu**, baru dashboard. API lama menolak request dashboard baru (CORS tanpa credentials).
