# Agent instructions

## Purpose and scope

SendGrid mail transport for WordPress multisite, as a must-use plugin. Work only in this repository. This repository is public: link to private registries, never copy from them.

## Governing sources

- [Definition of Completeness](https://github.com/Starisian-Technologies/sparxstar-architecture-governance-registry/blob/main/standards/definition-of-completeness.md) and [review rules](https://github.com/Starisian-Technologies/sparxstar-architecture-governance-registry/blob/main/standards/review-rules.md)
- [Invariants that apply here](.github/instructions/invariants.md)
- [Code Conformance](https://github.com/Starisian-Technologies/sparxstar-code-conformance): shared workflows and releases
- [Product Specification Registry](https://github.com/Starisian-Technologies/sparxstar-product-specification-registry): no spec is registered for this product
- [Contracts Registry](https://github.com/Starisian-Technologies/sparxstar-contracts-registry)
- [Diagnostics contract](https://github.com/Starisian-Technologies/sparxstar-infrastructure-contract-specification)

## Rules

- Never ask the owner for credentials, keys, secrets or App settings.
- Do not use administrative repository operations connectors.
- Do not tag, release or deploy without the owner's authorisation. release-please owns version numbers and `CHANGELOG.md`.
- Do not commit `vendor/`. The release build adds it.
- Every source file opens with a header from [LICENSE_HEADER.md](LICENSE_HEADER.md).
- Verify packages, action pins and SendGrid behaviour at the source before relying on them.

## Verify before a pull request

```bash
composer lint && composer analyze && composer test
scripts/build-release.sh
python3 .github/scripts/check-license-headers.py
```

Changes to the tables, signature check, encryption or stored data need full verification.
