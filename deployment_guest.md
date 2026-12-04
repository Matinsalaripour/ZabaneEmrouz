# ZabaneEmrouz – Deployment & Production Notes

## 1. Environments

This project has two environments:

- **Local:** Windows development environment at `D:\ZabaneEmrouz\public_html`
- **Production:** cPanel shared hosting.

The GitHub repository is the source of truth for application code.

## 2. Production Hosting

- Hosting type: cPanel Shared Hosting
- Application: PHP + MySQL
- PHP version: 8.1.34
- Deployment method: GitHub Actions via FTPS
- Deployment branch: `main`
- Production document root: `public_html`

## 3. Deployment Rules

- Pushing to `main` triggers the deployment workflow.
- The deployment workflow uploads application files to the production hosting.
- `config.php` is not tracked by Git and must never be overwritten by deployment.
- Production configuration must be maintained directly on the hosting server.
- Never commit database credentials, passwords, API keys, or other secrets.
- Do not modify deployment exclusions or FTP configuration without checking the existing workflow first.

## 4. Production Configuration

The production `config.php` is maintained separately from the repository.

It contains:
- Production database connection settings
- Session initialization
- Application configuration
- Shared student integration

The production config loads:

`includes/shared_student.php`

Do not replace the production config with the local config.

## 5. Shared Student Account

The application supports a shared student account.

- The shared account does not have a separate database user.
- Its credentials are stored outside the public web root.
- The credential file is located one directory above `public_html`.
- The helper reads credentials from `shared_student_credentials.php`.
- The password is stored as a PHP password hash.
- Never expose, log, commit, or overwrite this credential file.

The shared student session uses:

`$_SESSION['user']['shared_student']`

The shared account has restricted access to:
- `parent/dashboard.php`
- `parent/leitner.php`
- `parent/quiz.php`
- `parent/podcast.php`
- `parent/podcast_play.php`
- `podcast/media.php`

Shared student activity must not create persistent student progress or update normal student last-seen data unless explicitly designed and reviewed.

## 6. Important Instructions for GitHub Copilot

Before changing deployment or authentication code:

1. Inspect the existing implementation and workflow.
2. Preserve the separation between local and production configuration.
3. Never assume that a successful GitHub Actions run means production configuration has been updated.
4. Do not create or commit production credentials.
5. Do not remove shared student access restrictions without explicit instruction.
6. Explain any required manual changes on cPanel separately from code changes.
7. Validate PHP syntax and inspect `git diff` before recommending a commit.

When a task involves production behavior, identify which changes belong in GitHub and which must be performed directly on cPanel.