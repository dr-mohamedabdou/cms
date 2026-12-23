# Jobs

The first-party Jobs module (ADR-038, `docs/MODULES.md`): vacancies as content of the type `job`, with a closing date, type, location, salary, reference and a way to apply.

- `/jobs` lists open vacancies (closing now or later, or with no closing date), closing soonest first; `/jobs?view=closed` lists closed ones.
- A vacancy's page shows its details first, unless the editor placed the "Vacancy details" block elsewhere.
- The "Open vacancies" block lists open vacancies on any page.
- While a vacancy is open, its page carries schema.org `JobPosting` data; once it closes, it no longer does.

Run its own tests (they need the `CMS_TEST_DB_*` variables):

```bash
vendor/bin/phpunit -c extensions/plugins/jobs/phpunit.xml.dist
```
