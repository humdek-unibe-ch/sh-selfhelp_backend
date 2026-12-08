<!--
SPDX-FileCopyrightText: 2026 Humdek, University of Bern
SPDX-License-Identifier: MPL-2.0
-->

# Architecture layers (Deptrac)

Audience: Developers and technical operators.
Status: active.
Applies to: SelfHelp2 Symfony backend.
Last verified: 2026-12-08.
Source of truth: `deptrac.yaml`, `deptrac.baseline.yaml`, and `composer deptrac` in this repository.

Deptrac enforces the backend layer rules of `concepts/rules.md` **1.4b**.
It runs in the same CI job as PHPStan (`core-backend-check`) and fails on
any new layer break. Today's breaks live in a shrinking baseline (F575).

## Layers

| Layer | Collects | May depend on | Must not depend on |
| --- | --- | --- | --- |
| `Controller` | `App\Controller\` | `Service`, `ApiResponseFormatter`, `Entity`, `HttpStatus`, `HttpRequest`, `Infrastructure`, `Vendor` | `Repository`, `Persistence` |
| `Service` | `App\Service\` except `ApiResponseFormatter` | `Service`, `ApiResponseFormatter`, `Repository`, `Entity`, `Persistence`, `HttpStatus`, `Infrastructure`, `Vendor` | `HttpRequest`, `Controller` |
| `ApiResponseFormatter` | `App\Service\Core\ApiResponseFormatter` | `Service`, `Entity`, `HttpStatus`, `HttpRequest`, `Infrastructure`, `Vendor` | (named exception: may build responses) |
| `Repository` | `App\Repository\` | `Entity`, `Persistence`, `Vendor`, `Infrastructure` | `Service`, `Controller` |
| `Entity` | `App\Entity\` | `Entity`, `Repository` (Doctrine `repositoryClass` only), `Vendor` | `Service`, `Controller` |
| `Persistence` | `Doctrine\ORM\EntityManagerInterface`, `Doctrine\ORM\QueryBuilder`, `Doctrine\DBAL\Connection`, `Doctrine\DBAL\Query\QueryBuilder`, `Doctrine\Persistence\ManagerRegistry` | (external tokens) | — |
| `HttpStatus` | `Symfony\Component\HttpFoundation\Response`, `Symfony\Component\HttpFoundation\File\UploadedFile` | (external tokens) | — |
| `HttpRequest` | `Request`, `RequestStack`, `JsonResponse`, `BinaryFileResponse`, `StreamedResponse`, `ResponseHeaderBag`, everything under `Symfony\Component\HttpKernel\` | (external tokens) | — |
| `Infrastructure` | every other `App\` class (`Command`, `EventListener`, `Security`, `Plugin`, `Routing`, `Util`, `Navigation`, `Doctrine`, `DataFixtures`, `Exception`, …) | all App layers plus Persistence / HTTP / Vendor | — |
| `Vendor` | locked production package roots (`Symfony\`, `Doctrine\`, `Psr\`, `JsonSchema\`, `Lexik\`, `JWadhams\`, `Composer\`, `Nelmio\`, `Jfcherng\`, `Mustache\`, `Predis\`, `Twig\`, `Monolog\`, `Egulias\`, `Lcobucci\`), excluding the Persistence and HTTP tokens above | (external tokens) | — |

## Allowed exceptions

- **`Response` status-code constants** and **`UploadedFile`** in services (`HttpStatus`): decided 2026-12-07; services must not take request objects or build responses.
- **`repositoryClass` on entities**: naming the repository in the Doctrine mapping attribute is not a runtime call; Entity → Repository is allowed for that.
- **`ApiResponseFormatter`**: the one service allowed to use `HttpRequest` (builds `JsonResponse`). It is **not** in the baseline; it has its own layer.
- **Unconstrained folders**: everything under `Infrastructure` is not judged as Controller / Service / Repository / Entity. New product code still belongs in the four layers when it fits them.

## No plugin code in core

`composer deptrac` runs with `--fail-on-uncovered`. A dependency from `src/`
on a class that is neither `App\`, a PHP built-in, nor in the `Vendor` /
Persistence / HTTP layers fails. That catches an accidental import of a
plugin namespace (or any other unknown root).

## Baseline (F575)

File: `deptrac.baseline.yaml`, imported from `deptrac.yaml`.

It holds only today's layer breaks (F575):

| Family | Unique edges (2026-12-08) |
| --- | --- |
| Controller → Repository | 5 |
| Controller → Persistence | 3 |
| Service → HttpRequest | 18 |
| Repository → Service | 20 |

The baseline only shrinks. A new break is fixed, not added. Never put
`ApiResponseFormatter` into it.

## How to run

```bash
composer deptrac
```

That expands to:

```bash
deptrac analyse --no-progress --fail-on-uncovered
```

No database or kernel boot is required. Config: `deptrac.yaml` at the
repository root. Cache: `.deptrac.cache` (gitignored).

## How to read a violation

A console line names the depender, the forbidden dependency, and the
layer of that dependency (for example `(Persistence)` or `(HttpRequest)`).
Fix by moving the call behind a service (controller → repository), by
stopping the service from touching the request / building a response, or
by stopping a repository from calling a service. Do **not** extend the
baseline.

## CI

Job `core-phpstan` in `.github/workflows/core-backend-check.yml` runs
`composer deptrac` after `composer phpstan`, with no `continue-on-error`
and no `|| true`.

Related: [24-core-phpstan-gate.md](./24-core-phpstan-gate.md),
[23-ci-quality-gate.md](./23-ci-quality-gate.md).
