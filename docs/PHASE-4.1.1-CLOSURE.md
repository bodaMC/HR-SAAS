# Phase 4.1.1 final owner policy — 2 December 2026

Prepared publication document; not copied into the owner repository. Earlier delivery reports describing retrospective leave correction as tenant-Super-User-only are historical and superseded. Original packages/checksums remain unchanged.

## Approved authorization

Authorized HR Administrator and tenant System Super Admin accounts may correct or cancel approved leave and permissions, including requests that have started or ended. Employees may withdraw their own pending requests but cannot cancel approved requests.

Approved corrections require a reason, preserve the original approvals, record the administrative audit action, notify affected participants and reverse applicable original postings transactionally and exactly once. Requests are not hard-deleted. Unknown historical usage retains documented reconciliation.

`requests.correct_leave_retrospective` remains protected and outside assignable groups. It is included in the default HR Administrator permissions and the tenant System Super Admin definition. Protected permissions cannot be delegated through custom roles. Platform administration is separate from tenant correction authority. The registry's legacy System-Super-Admin-only header does not describe the complete current role matrix; explicit system-role definitions govern the approved HR grant.

Cross-department substitution uses an explicit tenant role permission and grants no managerial authority. Source-specific manager/deputy/project/executive eligibility, sequential approval and department-head executive destinations remain enforced.

## Verification and limits

Owner-reported post-amendment verification: 121 focused tests, 956 assertions, exit 0, dotenv warnings. Independent closure checks: 22 existing UAT/HR-definition/delegation tests passed, 197 assertions, exit 0, on disposable PostgreSQL. A four-case approved-leave repeat passed with 22 assertions and zero warnings after providing an empty synthetic `.env.testing`.

Reproduced warnings were suppressed `file_get_contents(.../.env): No such file or directory` events at phpdotenv Reader.php:73. The intentionally absent environment file caused them; an empty synthetic testing environment removed them without copying live credentials or suppressing unrelated warnings. Use explicit disposable database variables for QA.

Backend amendment syntax checks passed. Earlier full-suite/browser evidence and owner functional UAT were retained; integration, migrations, reconciliation and complete UAT were not repeated. This closure proposes no application behavior/dependency change.

Legacy numeric leave types require tenant-reviewed accounting categories while retaining their codes and activation states. Classification does not reconstruct historical charges. Annual consumption requires approved allocation setup. Review tenant timezone where the UTC fallback is unsuitable. Phase 4.2 calculations remain deferred.

The separate local closure report records publication prerequisites. Commit, push, merge and deployment require explicit owner authorization. Publish an explicit reviewed source/test/documentation path list; exclude live environments, dumps/backups, private QA material, dependencies and generated caches. Preserve unrelated Gender.php and AGENTS.md edits for owner review.
