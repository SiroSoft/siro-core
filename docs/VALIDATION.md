---
title: V AL ID AT IO N
description: SiroPHP V AL ID AT IO N reference
sidebar_position: 13
sidebar_label: V AL ID AT IO N
---

# Validation

siro-core provides a lightweight, zero-dependency validation engine via `Validator` and `FormRequest`. Validation errors are automatically translated via `Lang` and fall back to English defaults.

---

## Basic Usage

### Validator::make()

```php
use Siro\Core\Validator;

$input = [
    'email' => 'user@example.com',
    'password' => 'secret123',
    'age' => '25',
];

$rules = [
    'email'    => 'required|email',
    'password' => 'required|min:8',
    'age'      => 'required|numeric|min:18',
];

$errors = Validator::make($input, $rules);

if ($errors === []) {
    // all good
} else {
    // $errors = ['email' => ['Email is required'], ...]
}
```

### $request->validate()

Throws `ValidationException` (422 response) on failure. Returns only the validated fields.

```php
public function store(Request $request): Response
{
    $data = $request->validate([
        'title'  => 'required|min:3|max:255',
        'body'   => 'required',
        'email'  => 'required|email|unique:users,email',
    ]);

    // $data contains only the validated keys
    User::create($data);

    return new Response(['success' => true], 201);
}
```

---

## Available Rules

> **What this table promises is what the code enforces.** Every rule
> listed here is implemented, and an unknown rule name throws
> `InvalidArgumentException` instead of passing silently — a typo in
> a rule string is a programmer error, not a skipped check. (Empty
> rule segments, e.g. from a trailing `|`, are ignored.)

| Rule        | Description                                                 |
|-------------|-------------------------------------------------------------|
| `required`  | Field must be present and not `null` / empty string (after trimming) / **empty array**. `false` and `0` still pass. |
| `nullable`  | Allow null/empty values (skips other rules when null)       |
| `email`     | Must be a valid email address (`filter_var`, `FILTER_VALIDATE_EMAIL`) |
| `numeric`   | Must be numeric (`is_numeric`)                              |
| `integer`   | Must be a real integer or an integer-like string. **Booleans and floats are rejected** — `true` no longer passes as `1`, and `1.0` no longer passes as an integer. |
| `string`    | Must be a string (`is_string`); integers, floats and booleans fail. |
| `array`     | Must be an array (`is_array`). |
| `boolean`   | Must be `true`/`false`, `1`/`0`, or `'1'`/`'0'`/`'true'`/`'false'`. `'yes'`, `'no'`, `'on'`, `'off'`, `2`, … fail. |
| `bool`      | Alias of `boolean` with identical semantics (Laravel-style name, added for issue #134). |
| `date`      | Must be a real calendar date in strict ISO form: `Y-m-d` or `Y-m-d H:i:s`. Relative strings (`'tomorrow'`), bare timestamps (`1`) and impossible dates (`2026-02-30`) fail. |
| `date_format:FMT` | Must be a string that parses under `FMT` (a PHP `DateTime` format, e.g. `date_format:Y-m-d`, `date_format:d/m/Y`, `date_format:H:i:s`) **and round-trips exactly** — impossible dates (`2026-02-30` under `Y-m-d`), non-padded fields (`2026-2-3` under `Y-m-d`) and trailing data fail. A wrong-format value is a validation failure, never an exception. The format cannot contain `\|` (it would split the rule string). Omitting the format (`date_format` with no `:FMT`) throws `InvalidArgumentException` — that is a programmer error in the rule string. |
| `url`       | Must be a valid URL                                         |
| `file`      | Must be a valid uploaded file (`UploadedFile` + `isValid()`) |
| `image`     | Must be a valid uploaded image file: `UploadedFile::isImage()` cross-checks the claimed extension against the detected MIME type (`jpeg`/`png`/`gif`/`webp`). Non-file values and non-image files fail. |
| `min:N`     | Minimum length / value / file size in KB. **Uniform rule:** numeric values and numeric strings compare numerically; non-numeric strings compare by (trimmed) length. Booleans always fail. |
| `max:N`     | Maximum length / value / file size in KB — same uniform rule as `min`. (A field literally named `phone` is no longer special-cased to length: digit-only phone strings compare numerically, so use `regex` for phone length.) |
| `size:N`    | Measured size must equal `N` **exactly** (Laravel semantics, adapted to the `min`/`max` uniform rule): numbers and **numeric strings** compare by numeric value (`'123'` has size 123, not length 3 — unlike Laravel, which measures length unless a numeric rule is present); non-numeric strings compare by (trimmed) length (`'VND'` passes `size:3`); arrays compare by element count (`[1,2]` passes `size:2`, with or without an `array` rule); valid uploaded files compare by size in KB (ceil), as in `min`/`max`. Booleans always fail. A missing or non-numeric `N` throws `InvalidArgumentException` (programmer error in the rule string). |
| `confirmed` | Field must match `{field}_confirmation`                     |
| `in:a,b,c`  | Value must be one of the comma-separated list               |
| `regex:/pattern/` | Must match the given regular expression. An uncompilable pattern is a validation failure, never a raw PHP warning. |
| `unique:table,column` | Value must not exist in the database table      |
| `exists:table,column` | Value must exist in the database table           |
| `required_if:field,value` | Required when another field equals a value — compared strictly, **plus loose numeric equivalence**, so `required_if:flag,1` fires for the integer `1` and float `1.0` (e.g. JSON-decoded) as well as the string `'1'`. |

### Strictness and aliases (issue #134)

Since the post-1.6.1 enforcement round (shipped in 1.6.2, present in
1.6.3), the Validator is **strict**:

- An **unknown rule name throws** `InvalidArgumentException`. Before
  that round, unknown names were silently ignored, so a typo — or a
  Laravel-style name core did not implement — meant "no check".
  Upgrading a consumer across that boundary can therefore turn
  previously-passing requests into exceptions; that is deliberate
  (a rule string that does nothing is a bug), but it is a behaviour
  change to plan for. See `UPGRADE.md`.
- `array`, `string`, `boolean` and `image` are **enforced**. They
  were previously unregistered names and were silently ignored like
  any unknown rule; code that validated with e.g. `nullable|array`
  and then did its own `is_array()` check now gets a
  `ValidationException` from `$request->validate()` first.
- The Laravel-style names consumers actually use are supported as
  real rules instead of throwing: **`bool`** (alias of `boolean`),
  **`size:N`** and **`date_format:FMT`** (semantics in the table
  above). Genuinely unknown names still throw.

### Wildcard rules

| Rule pattern | Description |
|---|---|
| `tags.*` | Every element of the `tags` array is validated against the rule. A non-array `tags` value fails; a missing `tags` field is skipped (give `tags` its own rule if it is required). |
| `items.*.product_id` | The nested field is validated for every element of `items`. **A non-array element fails** (reported on `items.N`) instead of being skipped. |

### Known limitations (current behaviour)

- `image` accepts a value only when it is a real uploaded image:
  `UploadedFile::isImage()` requires `isValid()`, which in turn
  requires `is_uploaded_file()` — so a positive `image` pass can
  only happen for a genuine HTTP upload, not for a file assembled
  in a test. Negative cases (non-file values, non-image files) are
  covered by tests.
- `date` accepts only `Y-m-d` and `Y-m-d H:i:s`. Other formats
  (`d/m/Y`, RFC strings, …) fail even when they describe a real
  date — use `date_format:FMT` for a specific format instead of
  falling back to `strtotime()`.
- `pdf` / `extensions` are **not** `Validator` rules: they are
  handled by `Request::validateFile()` only. Using them in a
  `Validator::make()` / `$request->validate()` rule string throws
  (unknown rule).

### Rule Examples

```php
$rules = [
    // String rules
    'username' => 'required|min:3|max:50',
    'email'    => 'required|email|unique:users,email',
    'bio'      => 'nullable|max:1000',

    // Numeric rules
    'age'    => 'required|integer|min:18|max:120',
    'price'  => 'required|numeric|min:0.01',
    'rating' => 'required|numeric|min:1|max:5',

    // Enumerated values
    'role' => 'required|in:admin,editor,viewer',

    // Pattern matching
    'phone' => 'required|regex:/^\+?[0-9]{10,15}$/',

    // Database checks
    'category_id' => 'required|integer|exists:categories,id',
    'slug'        => 'required|unique:posts,slug',

    // Confirmation
    'password' => 'required|min:8|confirmed',

    // Conditional requirement
    'coupon_code' => 'required_if:has_coupon,yes',

    // File uploads
    'avatar' => 'required|file|image|max:2048', // 2 MB max — `image` checks extension vs MIME
    'document' => 'nullable|file|max:10240',    // 10 MB max
];
```

### File Validation

File rules are validated against `UploadedFile` instances. The `file` rule must come first for file fields.

```php
$rules = [
    'photo' => 'required|file|image|min:10|max:2048',
];
```

- `min` / `max` on files refer to **kilobytes**
- `file` checks the value is a valid `UploadedFile`
- `image` checks the value is a valid uploaded image (`UploadedFile::isImage()` — extension cross-checked against the detected MIME type, `jpeg`/`png`/`gif`/`webp` only)
- Files are automatically merged with body data in `$request->validate()`

---

## Custom Error Messages

### Validator::messages() (new in v0.24)

Override default error messages globally before validation:

```php
Validator::messages([
    'required' => ':field is mandatory',
    'email'    => ':field must be a valid email address',
    'min'      => ':field needs at least :min characters',
    'unique'   => ':field is already taken',
    'in'       => ':field must be one of: :values',
]);
```

The `validation.X` keys map to translation keys used by `Lang::get()`. Available keys:

| Key                    | Default message                         |
|------------------------|-----------------------------------------|
| `validation.required`  | `:field is required`                    |
| `validation.email`     | `:field must be a valid email`          |
| `validation.numeric`   | `:field must be numeric`                |
| `validation.integer`   | `:field must be an integer`             |
| `validation.date`      | `:field must be a valid date`           |
| `validation.url`       | `:field must be a valid URL`            |
| `validation.regex`     | `:field format is invalid`              |
| `validation.min`       | `:field must be at least :min`          |
| `validation.max`       | `:field must not exceed :max`           |
| `validation.unique`    | `:field already exists`                 |
| `validation.exists`    | `:field does not exist`                 |
| `validation.confirmed` | `:field confirmation does not match`    |
| `validation.in`        | `:field must be one of: :values`        |
| `validation.file`      | `:field must be a valid file`           |
| `validation.image`     | `:field must be an image`               |
| `validation.string`    | `:field must be a string`               |
| `validation.boolean`   | `:field must be a boolean`              |
| `validation.array`     | `:field must be an array`               |
| `validation.size`      | `:field must be :size`                  |
| `validation.date_format` | `:field must match the format :format` |

---

## Custom Rules

### Validator::extend()

Register a custom rule with a callback. Return `true` for valid, or a string error message (use `:field` as placeholder).

```php
Validator::extend('phone', function ($value, $field, $input, $parameter) {
    return preg_match('/^\+?[0-9]{10,15}$/', (string) $value)
        ? true
        : ':field is not a valid phone number';
});

// Then use it:
$rules = ['contact' => 'required|phone'];
```

```php
Validator::extend('strong_password', function ($value) {
    if (strlen((string) $value) < 8) {
        return ':field must be at least 8 characters';
    }
    if (!preg_match('/[A-Z]/', (string) $value)) {
        return ':field must contain an uppercase letter';
    }
    if (!preg_match('/[0-9]/', (string) $value)) {
        return ':field must contain a number';
    }
    return true;
});

$rules = ['password' => 'required|strong_password|confirmed'];
```

Custom rules are checked **before** built-in rules, so they can override.

---

## FormRequest Pattern

Create a dedicated form request class for complex validation logic:

```php
namespace App\Requests;

use Siro\Core\FormRequest;

class StoreUserRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name'     => 'required|min:2|max:100',
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|min:8|confirmed',
            'role'     => 'required|in:admin,editor',
        ];
    }

    public function authorize(): bool
    {
        return $this->request->user() !== null
            && $this->request->user()['role'] === 'admin';
    }

    public function messages(): array
    {
        return [
            'role.in' => 'The role must be admin or editor.',
        ];
    }
}
```

Then type-hint in your controller for automatic validation:

```php
use App\Requests\StoreUserRequest;

class UserController extends Controller
{
    public function store(StoreUserRequest $req): Response
    {
        $data = $req->validated(); // validated data only
        // or
        $data = $req->all();       // all validated input

        if ($req->fails()) {
            return new Response(['errors' => $req->errors()], 422);
        }

        $user = User::create($data);
        return new Response($user, 201);
    }
}
```

---

## ValidationException Handling

When `$request->validate()` fails, a `ValidationException` is thrown. The framework catches it and returns a consistent JSON 422 response.

```php
use Siro\Core\ValidationException;

throw new ValidationException(
    ['email' => ['The email field is required.']],
    'Validation failed'
);
```

Manually catching in controllers:

```php
use Siro\Core\ValidationException;

public function store(Request $request): Response
{
    try {
        $data = $request->validate([
            'email' => 'required|email',
        ]);
    } catch (ValidationException $e) {
        // Access structured errors
        $errors = $e->errors(); // ['email' => ['Email is required']]

        // Or use the built-in 422 response
        return $e->toResponse();
    }
}
```

---

## Error Response Format

All validation failures produce a standardized JSON response with HTTP 422:

```json
{
    "success": false,
    "message": "Validation failed",
    "data": null,
    "errors": {
        "email": [
            "Email is required"
        ],
        "password": [
            "Password must be at least 8 characters",
            "Password confirmation does not match"
        ]
    },
    "meta": []
}
```

Generated by `ValidationException::toResponse()`:

```php
public function toResponse(): Response
{
    return new Response([
        'success' => false,
        'message' => $this->getMessage(),
        'data'    => null,
        'errors'  => $this->errors,
        'meta'    => [],
    ], 422);
}
```
