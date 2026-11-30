---
title: Model
description: SiroPHP Model API reference
sidebar_position: 2
sidebar_label: Model
---

# Model API Reference

Active Record ORM: one model class maps to one database table. Models
extend `Siro\Core\Model` (serialization behaviour lives in the
`ModelSerialization` trait, query behaviour in `DB\ModelQueryBuilder`).

```php
use Siro\Core\Model;

class User extends Model
{
    protected string $table = 'users';        // default: snake_case plural of the class name
    protected array $fillable = ['name', 'email'];
    protected array $hidden = ['password'];   // excluded from toArray()/JSON
    protected array $casts = ['is_admin' => 'boolean', 'meta' => 'array'];
    protected array $appends = ['full_name']; // virtual attributes in toArray()
}
```

---

## Querying

Every static query method returns a `ModelQueryBuilder` (chainable) unless
noted. The full builder surface — `where`, `join`, `groupBy`, `orderBy`,
`limit`, `paginate`, raw expressions — is documented in
[DATABASE.md](../DATABASE.md).

| Method | Returns | Notes |
|--------|---------|-------|
| `Model::find($id)` | `?static` | `null` when missing; `findOrFail($id)` throws instead |
| `Model::query()` | `ModelQueryBuilder` | start a query explicitly |
| `Model::where($col, $opOrValue, $value = null)` | `ModelQueryBuilder` | `where('age', '>', 18)` or `where('active', 1)` |
| `Model::all()` | `array` | all rows, hydrated |
| `Model::first()` / `Model::get()` | `?self` / `array` | |
| `Model::count($col = '*')` | `int` | |
| `Model::select(...$cols)` | `ModelQueryBuilder` | |
| `Model::orderBy($col, $dir = 'asc')` | `ModelQueryBuilder` | |
| `Model::limit($n)` / `Model::offset($n)` | `ModelQueryBuilder` | |
| `Model::paginate($perPage = 15, $page = 1)` | `array` | `['data' => […], 'meta' => ['page' => …, 'per_page' => …, 'total' => …, 'last_page' => …]]` |
| `Model::cursor()` | `\Generator` | memory-efficient row-by-row iteration |
| `Model::with(...$relations)` | `ModelQueryBuilder` | eager loading (prevents N+1) |
| `Model::without(...$relations)` | `ModelQueryBuilder` | exclude default eager loads |

```php
$admins = User::where('is_admin', true)->orderBy('created_at', 'desc')->limit(10)->get();
$page   = User::where('active', 1)->paginate(15, 2);
$user   = User::findOrFail(42);
```

### Relation-count conditions: `has()`

```php
User::has('posts');            // users with ≥ 1 post  (EXISTS …)
User::has('posts', '>=', 3);   // users with ≥ 3 posts (COUNT(*) subquery)
```

The operator is validated verbatim against an allow-list
(`=`, `!=`, `<>`, `>`, `>=`, `<`, `<=`, `LIKE`, `NOT LIKE`). Any other
operator throws `RuntimeException('Unsupported SQL operator: …')` — it is
never silently rewritten (an earlier version coerced `<` into `>=` and
returned wrong rows). Nested relations are not supported by `has()` — use
`whereHas()` for those. See [DATABASE.md](../DATABASE.md#relation-count-conditions-has) for the full behaviour note.

---

## Creating & saving

| Method | Notes |
|--------|-------|
| `Model::create($attributes)` | mass-assigns `$fillable` only, saves, returns the instance |
| `$model->fill($attributes)` | mass-assigns `$fillable` only, no save |
| `$model->save()` | insert if new, update if existing; returns `bool` |
| `$model->update($attributes)` | fill + save; returns `bool` |
| `Model::firstOrCreate($attrs, $values = [])` | find or insert |
| `Model::firstOrNew($attrs, $values = [])` | find or instantiate (no save) |
| `Model::updateOrCreate($attrs, $values)` | find + update, or insert |
| `$model->delete()` | hard delete by default; soft delete (sets `deleted_at`) when the model uses the `Siro\Core\DB\SoftDeletes` trait |
| `$model->forceDelete()` | hard delete even with soft deletes (also fires the `forceDeleted` observer event) |

```php
$user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
$user->update(['name' => 'Ada Lovelace']);
$user->delete();        // hard delete — unless the model uses the SoftDeletes trait
$user->forceDelete();   // really gone, even with SoftDeletes
```

Only `$fillable` attributes are mass-assignable; everything else passed to
`create()`/`fill()`/`update()` is ignored. Use `setFillable()` /
`setAttribute()` for explicit per-attribute control, and
`getAttribute()` / `setAttribute()` (or `$model->name` magic access) for
single values. Accessors run first: a `getFullNameAttribute()` method is
called when reading `$model->full_name`.

---

## Casts

Declare per-attribute casts in `$casts`. Casts apply when **reading**
(`getAttribute()` / `toArray()` / JSON) and, for `bool`/`json`, when
**writing** (`castForDatabase()` encodes them for storage).

| Cast | Read behaviour | Write behaviour |
|------|---------------|-----------------|
| `int`, `integer` | numeric → `(int)`, non-numeric → `0` | stored as-is |
| `float`, `double`, `real` | numeric → `(float)`, non-numeric → `0.0` | stored as-is |
| `string` | scalar → `(string)`; `bool` → `'1'` / `''`; other → `''` | stored as-is |
| `bool`, `boolean` | `(bool)` cast | encoded as `1` / `0` (`null` stays `null`) |
| `array` | array kept; JSON string → `json_decode(…, true) ?? []`; other → `[]` | **v1.6.1 limitation:** not encoded on save — an array value is stored as the literal string `"Array"` (see note below) |
| `object` | object kept; JSON string → `json_decode(…)`; other → `null` | **v1.6.1 limitation:** not encoded on save — an object value fatals on save (see note below) |
| `json` | valid JSON string → native value; invalid JSON string returned untouched (legacy plain-text rows are never swallowed into `[]`) | array/object → `json_encode()`; a non-JSON string is encoded, an already-JSON string is kept |
| `datetime`, `date` | `DateTimeInterface` → `'Y-m-d H:i:s'` string; date string → `new DateTime(…)` | stored as-is |

```php
protected array $casts = [
    'is_admin'   => 'boolean',
    'score'      => 'float',
    'meta'       => 'array',    // stored as JSON, read back as array
    'created_at' => 'datetime',
];
```

`null` values are never cast — a `null` attribute reads back as `null`
regardless of its declared cast. Unknown cast names are ignored (the raw
value is returned).

> **Note (v1.6.1):** `array` / `object` casts round-trip on **read** only.
> On save, `castForDatabase()` encodes only `bool` / `json` — an `array`
> value is stored as the literal string `"Array"` and an `object` value
> fatals. Until the post-v1.6.1 fix (core lane, M14) lands, use the `json`
> cast for attributes you need to write as arrays/objects, or encode the
> value yourself before saving.

---

## Relations

Define relations as methods returning a relation object; access them as
properties (`$user->posts`) or eager-load them (`User::with('posts')`).

```php
class User extends Model
{
    public function posts()    { return $this->hasMany(Post::class); }
    public function profile()  { return $this->hasOne(Profile::class); }
    public function roles()    { return $this->belongsToMany(Role::class); }
    public function company()  { return $this->belongsTo(Company::class); }
}
```

| Relation | Description |
|----------|-------------|
| `hasOne($related)` / `hasMany($related)` | related rows keyed by this model's key |
| `belongsTo($related)` | this model holds the foreign key |
| `belongsToMany($related)` | via a pivot table |

Related helpers:

| Method | Notes |
|--------|-------|
| `$model->load(...$relations)` | eager-load relations on an existing instance |
| `$model->loadMissing(...$relations)` | load only relations not already loaded |
| `$model->loadCount(...$relations)` | load `<relation>_count` attributes without the rows |
| `$model->getRelation($name)` / `setRelation($name, $value)` | direct relation access |
| `$model->refresh()` / `$model->fresh()` | re-read the row from the DB (`fresh()` returns a new instance or `null`) |
| `Model::getRelationAccessCount()` / `resetRelationAccessCount()` | N+1 detection counters (see [DATABASE.md](../DATABASE.md)) |

```php
$users = User::with('posts')->get();          // 2 queries, not N+1
$user->loadMissing('profile');
$user->loadCount('posts');                    // $user->posts_count
```

---

## Serialization

| Method | Notes |
|--------|-------|
| `$model->toArray()` | attributes (casts applied) + `$appends`, minus `$hidden` |
| `$model->jsonSerialize()` | `toArray()` (models are `JsonSerializable`: `json_encode($user)` works) |
| `$model->only($keys)` | subset of attributes as an array |
| `$model->append(...$attrs)` | add virtual attributes for this serialization |
| `$model->getHidden()` / `setHidden()` | control hidden attributes |
| `$model->getAppends()` / `setAppends()` | control appended virtual attributes |
| `Model::hydrate($attrs)` / `hydrateAll($rows)` | build instance(s) from raw DB rows without a query |
| `$model->syncOriginal()` | reset the "original" snapshot (used for dirty checking) |

```php
json_encode($user);            // {"id":1,"name":"Ada",...} — no "password" key
$user->only(['id', 'name']);   // ['id' => 1, 'name' => 'Ada']
```

---

## Observers & identity map

```php
User::observe(UserObserver::class);   // created/updated/deleted hooks
User::clearIdentityMap();             // drop the per-request instance cache
```

Models keep an identity map: `find()` for the same id within one request
returns the same instance. Clear it in long-running processes (queue
workers, tests) when fresh state matters.

---

## See also

- [DATABASE.md](../DATABASE.md) — query builder, migrations, transactions,
  the `has()` operator note, N+1 detection
- [Router API](Router.md) — routing and middleware
- [VALIDATION.md](../VALIDATION.md) — validating model input via `FormRequest`
