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

> **What this table promises is what the code enforces — read the
> "Actually enforced" notes.** Several rule names are accepted in a
> rule string but have no check behind them (they pass silently), and
> a few implemented rules are narrower than their names suggest. This
> is the current behaviour; implementing the missing rules is tracked
> work, not something this table may promise in advance. Unknown rule
> names are silently ignored — a typo in a rule string never errors.

| Rule        | Description                                                 |
|-------------|-------------------------------------------------------------|
| `required`  | Field must be present and not `null` / empty string (after trimming). **Empty arrays, `false`, and `0` pass** — only `null` and `''` fail. |
| `nullable`  | Allow null/empty values (skips other rules when null)       |
| `email`     | Must be a valid email address (`filter_var`, `FILTER_VALIDATE_EMAIL`) |
| `numeric`   | Must be numeric (`is_numeric`)                              |
| `integer`   | Must pass `filter_var(..., FILTER_VALIDATE_INT)`. Accepts integers and integer-like strings, **and booleans (`true` passes as `1`)**; rejects non-numeric strings. |
| `date`      | Must be `strtotime`-parsable (or a positive timestamp). **Impossible calendar dates pass** — `2026-02-30` is normalised to 2026-03-02 and accepted. Unparsable strings fail. |
| `url`       | Must be a valid URL                                         |
| `file`      | Must be a valid uploaded file (`UploadedFile` + `isValid()`) |
| `image`     | **Not implemented — silently ignored.** There is no MIME or extension check; any value passes. Do not rely on it to reject non-images. |
| `array`     | **Not implemented as a type check — silently ignored for non-array values.** A string or integer passes. Its only effect is as an opt-in: a non-empty array value is otherwise rejected for scalar rules, and listing `array` allows it through. |
| `boolean`   | **Not implemented — silently ignored.** Any value passes (`'yes'`, `1`, `'no'`, …). |
| `min:N`     | Minimum length/ value/ file size in KB                       |
| `max:N`     | Maximum length/ value/ file size in KB                       |
| `confirmed` | Field must match `{field}_confirmation`                     |
| `in:a,b,c`  | Value must be one of the comma-separated list               |
| `regex:/pattern/` | Must match the given regular expression             |
| `unique:table,column` | Value must not exist in the database table      |
| `exists:table,column` | Value must exist in the database table           |
| `required_if:field,value` | Required when another field equals a value — **compared strictly (`===`) against the string in the rule**, so `required_if:flag,1` fires only when the other field is the string `'1'`, not the integer `1` or boolean `true`. |

### Known limitations (current behaviour, not bugs to work around silently)

- `image`, `array`, and `boolean` have **no validation strategy** in
  `Validator.php` — they are accepted in a rule string and do nothing.
  Use `file` for uploaded-file checks, and a custom rule
  (`Validator::extend()`) or an explicit type check for image / array /
  boolean requirements until these rules are implemented.
- An **unknown rule name is silently ignored** (`'frobnicate'` passes
  any value). There is no "unknown rule" error — double-check rule
  names, because a typo means no validation at all for that rule.
- `required` does not reject empty arrays or `false`; `date` does not
  reject impossible calendar dates; `integer` accepts booleans.
  If your endpoint needs those rejections, add an explicit check
  (custom rule or controller-level guard) rather than relying on the
  rule name.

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
    // NOTE: `image` is not implemented (see "Available Rules") — the
    // `file` rule below is the only check that runs here.
    'avatar' => 'required|file|image|max:2048', // 2 MB max — `image` is a no-op today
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
- `image` is **not implemented** — there is no MIME-type check behind
  it, so it must not be relied on to reject non-images (see "Available
  Rules" / "Known limitations")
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
| `validation.array`     | `:field must not be an array`           |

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
