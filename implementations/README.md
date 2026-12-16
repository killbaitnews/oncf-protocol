# ONCF Implementations

Each implementation lives in a subdirectory named after its language, containing
its source code, instructions, build tools, and tests.

| Language | Implementation |
| --- | --- |
| Java / Spring Boot | [java/](java/README.md) |
| PHP 8.6 | [php/](php/README.md) |
| Python 3.12+ | [python/](python/README.md) |
| TypeScript / Node.js 24.14+ | [typescript/](typescript/README.md) |
| Go 1.26+ | [go/](go/README.md) |
| WordPress plugin / PHP 8.2+ | [wordpress/](wordpress/README.md) |

Future implementations will follow the same structure, with one directory per language.
Specifications and test vectors are shared from the repository
root: [SPECIFICATION.md](../SPECIFICATION.md),
[TEST_VECTORS.json](../TEST_VECTORS.json), and
[FEDERATION_SCENARIOS.json](../FEDERATION_SCENARIOS.json).
