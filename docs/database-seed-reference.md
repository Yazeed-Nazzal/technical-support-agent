# Student support database seed reference

## Development setup

This project uses the existing MySQL connection from `.env`. No AI tools, workflows, controllers, authorization, or purchase automation are included.

```sh
php artisan migrate --no-interaction
php artisan db:seed --no-interaction
# Or rerun only the training fixtures:
php artisan db:seed --class=TrainingDatabaseSeeder --no-interaction
php artisan test --compact tests/Feature/DatabaseInfrastructureTest.php
```

The training seeder refuses to run unless `APP_ENV` is `local` or `testing`, even with `--force`. Never install these credentials in production. Seed writes run in a transaction and model events are suppressed. Existing unrelated records are retained. Fixed records are matched by email, catalog title, order number, transaction reference, ticket number, or the unique ownership pair, so reruns do not duplicate them. Reruns update fixture values but do not delete extra records added during experiments or remove newly added enrollments from missing-enrollment scenarios. Use a separate disposable database for pristine scenario resets. Renaming a fixture's identifying key creates a new record on the next seed.

## Tables and relationships

- `users`: default Laravel authentication columns plus role (`student`, `support_agent`, `admin`; default `student`). Has many orders, enrollments, submitted tickets, and assigned tickets. Role is intentionally excluded from User mass assignment; the development seeder sets it explicitly.
- `courses`: title, optional description, price, active flag (default true), timestamps. Has many order items and enrollments.
- `orders`: belongs to user; unique order number, status (pending default, confirmed, completed, cancelled), total amount. Has many items, payment attempts, and tickets.
- `order_items`: belongs to order and course; historical unit price. Unique `(order_id, course_id)`; one item per course, no quantity column.
- `payments`: belongs to order; amount, status (pending default, paid, failed, refunded), payment method (card default, wallet, bank_transfer), nullable unique transaction reference, nullable paid timestamp. Multiple attempts per order are supported.
- `enrollments`: belongs to user and course; status (active default, inactive, cancelled), nullable enrollment timestamp. Unique `(user_id, course_id)`. Missing means no row. Enrollments are independent of orders and have no order foreign key.
- `support_tickets`: belongs to submitting user, optional order, and optional assigned employee (`assigned_to`). Unique ticket number; category, priority (medium default), status (open default), subject, description, source (customer default), optional resolution notes and timestamp. Composite indexes cover `(status, created_at)`, `(priority, created_at)`, `(assigned_to, created_at)`; a separate creation-date index supports chronological browsing.

All new tables have bigint primary keys and timestamps. Allowed value sets use database enums. Monetary columns are decimal(10,2), cast to two-decimal strings; custom timestamps cast to dates and course activity to boolean. No currency conversion, tax, discounts, or fees are modeled. Examples assume one consistent currency, with no currency column.

Deletion constraints preserve order history: users with orders or submitted tickets cannot be deleted; referenced courses cannot be deleted. Deleting an order cascades its items/payments and clears ticket order links. Deleting an assignee clears ticket assignment, subject to other user restrictions. User deletion cascades enrollments. No cross-table constraint verifies employee roles or ticket/order ownership; those application rules are deliberately left for later implementation.

## Development-only accounts

**Password for every account: `StudentSupport-Dev-Only-2026!`**

| Email                 | Name   | Role          | Orders                  |
| --------------------- | ------ | ------------- | ----------------------- |
| student1@example.test | Amina  | student       | ORD-101 through ORD-106 |
| student2@example.test | Omar   | student       | ORD-107 through ORD-109 |
| student3@example.test | Lina   | student       | ORD-110 through ORD-112 |
| student4@example.test | Yusuf  | student       | ORD-113 through ORD-115 |
| student5@example.test | Noor   | student       | None                    |
| support1@example.test | Sara   | support_agent | None                    |
| support2@example.test | Khaled | support_agent | None                    |
| admin@example.test    | Dana   | admin         | None                    |

Email verification timestamps are populated. Password hashes use Laravel's hashed cast. Authentication interfaces and role authorization are not implemented by this change. Numeric IDs are database-assigned; use the stable emails and record numbers when testing.

## Course catalog

Course labels below are reference labels, not primary keys.

| Label | Title              |  Price | Active |
| ----- | ------------------ | -----: | ------ |
| C1    | PHP Foundations    |  10.00 | yes    |
| C2    | Laravel Essentials |  20.00 | yes    |
| C3    | Database Design    |  30.00 | yes    |
| C4    | Vue Fundamentals   |  40.00 | yes    |
| C5    | API Design         |  50.00 | yes    |
| C6    | Software Testing   |  60.00 | yes    |
| C7    | Git Collaboration  |  70.00 | yes    |
| C8    | Web Security       |  80.00 | yes    |
| C9    | Cloud Fundamentals |  90.00 | yes    |
| C10   | Advanced SQL       | 100.00 | no     |

C10 is not included in any order. For a course/order mismatch, C2 does not belong to ORD-101.

## Order scenarios

S1-S4 refer to the student email numbers above. Enrollment states are per student/course, not per order.

| Order   | Owner | Courses |  Total | Order status | Payment attempts in time order | Enrollment by course  | Purpose                                    |
| ------- | ----- | ------- | -----: | ------------ | ------------------------------ | --------------------- | ------------------------------------------ |
| ORD-101 | S1    | C1      |  10.00 | completed    | paid                           | C1 active             | Successful purchase                        |
| ORD-102 | S1    | C2      |  20.00 | confirmed    | paid                           | C2 missing            | Payment succeeded, enrollment absent       |
| ORD-103 | S1    | C3      |  30.00 | pending      | failed                         | C3 missing            | Failed payment                             |
| ORD-104 | S1    | C4      |  40.00 | pending      | pending                        | C4 missing            | Pending payment                            |
| ORD-105 | S1    | C5      |  50.00 | completed    | paid                           | C5 inactive           | Inactive enrollment                        |
| ORD-106 | S1    | C6      |  60.00 | cancelled    | refunded                       | C6 active             | Intentional refund/access inconsistency    |
| ORD-107 | S2    | C1      |  10.00 | completed    | paid                           | C1 active             | Another student's order when testing as S1 |
| ORD-108 | S2    | C2      |  20.00 | completed    | failed, paid                   | C2 active             | Successful retry                           |
| ORD-109 | S2    | C3      |  30.00 | pending      | failed, failed, failed         | C3 missing            | Failed retries                             |
| ORD-110 | S3    | C1, C2  |  30.00 | confirmed    | paid                           | C1 active; C2 missing | Partial enrollment                         |
| ORD-111 | S3    | C3, C4  |  70.00 | completed    | paid                           | Both active           | Multi-course success                       |
| ORD-112 | S3    | C5      |  50.00 | pending      | pending                        | C5 missing            | Additional pending order                   |
| ORD-113 | S4    | C6, C7  | 130.00 | completed    | paid                           | Both active           | Multi-course success                       |
| ORD-114 | S4    | C8      |  80.00 | cancelled    | failed                         | C8 missing            | Cancelled failed purchase                  |
| ORD-115 | S4    | C9      |  90.00 | completed    | paid                           | C9 active             | Successful purchase                        |

All order totals equal their line-price sum. Each payment attempt records the full order total. Failed/pending attempts represent attempted funds, not additional captured revenue. Refunded represents a previously paid attempt whose current status is refunded; its original paid timestamp is retained. Do not sum all attempt amounts as revenue.

Each reference is `DEV-{order_number}-{attempt_number}`, for example `DEV-ORD-108-1` and `DEV-ORD-108-2`. All first attempts use card; second attempts use wallet; third attempts use bank_transfer. Attempts have creation timestamps of 2026-11-01 09:01:00, 09:02:00, and 09:03:00 respectively, making retry order explicit. Paid/refunded attempts have `paid_at` equal to their attempt timestamp; failed/pending attempts have null `paid_at`. Orders/catalog/users are created at 2026-11-01 09:00:00; seeded enrollments at 09:10:00. These are fixed database timestamps in the application's configured timezone.

## Support tickets

All tickets are created at 2026-11-02 10:00:00 and updated at 2026-11-03 12:00:00. Resolved/closed tickets have resolution notes and `resolved_at` of 2026-11-03 12:00:00. Notes indicate fixture review only; no workflow has repaired underlying scenarios. The `ai_agent` source is fixture data only.

| Ticket  | Student | Order   | Assignee   | Category         | Priority | Status      | Source        |
| ------- | ------- | ------- | ---------- | ---------------- | -------- | ----------- | ------------- |
| TKT-101 | S1      | ORD-101 | unassigned | payment_issue    | low      | open        | customer      |
| TKT-102 | S1      | ORD-102 | support2   | enrollment_issue | medium   | in_progress | ai_agent      |
| TKT-103 | S1      | ORD-103 | support1   | order_issue      | high     | resolved    | support_staff |
| TKT-104 | S1      | ORD-104 | support2   | other            | critical | closed      | customer      |
| TKT-105 | S1      | ORD-105 | support1   | payment_issue    | low      | open        | ai_agent      |
| TKT-106 | S1      | ORD-106 | support2   | enrollment_issue | medium   | in_progress | support_staff |
| TKT-107 | S2      | ORD-107 | support1   | order_issue      | high     | resolved    | customer      |
| TKT-108 | S2      | ORD-108 | support2   | other            | critical | closed      | ai_agent      |
| TKT-109 | S2      | ORD-109 | support1   | payment_issue    | low      | open        | support_staff |
| TKT-110 | S3      | none    | unassigned | enrollment_issue | medium   | in_progress | customer      |

Subjects are `Review ORD-...`, except TKT-110: `General learning platform question`. Ticket categories/statuses are varied independently for manual filtering practice, and do not imply any purchase workflow has executed.

Fresh fixture totals: **8 users, 10 courses, 15 orders, 18 order items, 18 payment attempts, 11 enrollments, 10 tickets**. Existing framework cache/job tables are retained; this change adds no jobs or workers.
