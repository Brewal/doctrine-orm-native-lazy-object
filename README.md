# Doctrine ORM Native Lazy Object UnitOfWork Reproducer

This is a small Doctrine-only PHPUnit reproducer. It does not use Symfony FrameworkBundle,
DoctrineBundle, or any application code.

## One-command run

```bash
docker compose run --rm test
```

That command builds a PHP 8.4 image, installs Composer dependencies, and runs PHPUnit.

Without Docker:

```bash
composer install
composer test
```

## What It Shows

The tests run with `nativeLazyObjects=true` and `nativeLazyObjects=false`.

The non-native lazy-object cases are the green control.

The native lazy-object cases currently fail on Doctrine ORM `3.6.3`:

1. Doctrine can create a managed association target that is considered initialized while
   `UnitOfWork::getOriginalEntityData()` is still empty.
2. Once a managed initialized entity has no original-data snapshot, mutating a scalar field
   can be missed by change tracking.

The second test intentionally forces the bad state with
`ReflectionClass::markLazyObjectAsInitialized()` to keep the consequence small and obvious.
The first test is the cleaner candidate for an upstream Doctrine ORM regression test because
it reaches the suspicious state through normal ORM APIs.
