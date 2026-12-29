# CodeIgniter 4 Application Starter - WaaaghNL Edition

## Setup
1. Clone the repo to local folder `git clone https://github.com/WaaaghNL/codeigniter4-appstarter.git .`
2. Run Composer `composer install` of `composer install --no-dev` to deploy to production, skips the development products form the composer.json
3. Copy sample.env to .env `cp sample.env .env`
4. Generate Key: `php spark key:generate`
5. Run Spark to migrate the DB `php spark migrate --all`
6. Create the first user. See [Create the First User](#create-the-first-user).
7. Edit the baseURL in the .env file

## Create the First User
A new installation has no users and no default password. The first user is a superadmin. Create this user on the server:

1. Make sure that the database migrations are complete: `php spark migrate --all`
2. Start the command:
   ```bash
   php spark users:create-superadmin
   ```
3. Type the email address. You use this address to log in.
4. Type the password, and then type it again. The terminal does not show the password. On Windows, the password is visible.
5. Wait for the message `The superadmin was created. You can log in now.`
6. Go to `/login` and log in with the email address and the password.
7. Go to `/shield` to create more users.

The password must have a minimum of 8 characters. It must not be a common password, and it must not contain your username or parts of your email address.

The username is `admin`. To use a different username:
```bash
php spark users:create-superadmin --username yourname
```

If the command finds an error, it does not create an account. Correct the error and start the command again.

The command only creates the first superadmin. If there is already a superadmin, it stops. Log in as that superadmin and create the other users at `/shield`.

## User Management
The user management pages are at `/shield`. The server checks each request against these rules:

| Action | Necessary right |
| --- | --- |
| See the user list | One of the `users.*` permissions |
| Create a user | `users.create` |
| Edit a user, or change the groups of a user | `users.edit` |
| Delete a user | `users.delete` |
| Edit or delete an account that can manage the site | Also `users.manage-admins` |
| Give or take away the group `admin` or `developer` | Also `users.manage-admins` |
| Edit or delete a superadmin, give or take away the group `superadmin` | You must be a superadmin |

- You cannot change your own groups. You cannot delete your own account.
- The last superadmin always stays.
- To change who has a right, edit `$matrix` in `app/Config/AuthGroups.php`.
- A group with an `admin.*` or `users.*` permission in the matrix gets the same protection as `admin`.
- The rules are in `app/Libraries/UserManagementPolicy.php`.

These rules apply to the web pages. A person who can run `php spark shield:user` on the server can change all accounts.

## CSRF Protection
CSRF protection is on for all POST, PUT, PATCH and DELETE requests.
- Put `<?= csrf_field() ?>` in each form.
- For JavaScript requests, send the token in the `X-CSRF-TOKEN` header.
- For an API that uses access tokens and not the session, add an exception in `app/Config/Filters.php`: `'csrf' => ['except' => ['api/*']]`.

## Allow User Registrations
Change `public bool $allowRegistration = false;` Line: `161:app/Config/Auth.php` to `true`

## Checks
GitHub runs these checks for each push and pull request. You can also run them on your computer:

| Check | Command |
| --- | --- |
| Tests | `composer test` |
| Security advisories in dependencies | `composer audit` |
| Static analysis | `vendor/bin/phpstan analyse` |
| Code style: show the problems | `vendor/bin/php-cs-fixer fix --dry-run --diff` |
| Code style: repair the problems | `vendor/bin/php-cs-fixer fix` |

GitHub also runs the tests with MariaDB, and Semgrep looks for security problems.

## Move to Production
Change the Environment from `development` to `production` in the .env file.

## Update
`composer update` whenever there is a new release of the framework.

When updating, check the release notes to see if there are any changes you might need to apply
to your `app` folder. The affected files can be copied or merged from
`vendor/codeigniter4/framework/app`.

# CodeIgniter 4 Application Starter

## What is CodeIgniter?

CodeIgniter is a PHP full-stack web framework that is light, fast, flexible and secure.
More information can be found at the [official site](https://codeigniter.com).

This repository holds a composer-installable app starter.
It has been built from the
[development repository](https://github.com/codeigniter4/CodeIgniter4).

More information about the plans for version 4 can be found in [CodeIgniter 4](https://forum.codeigniter.com/forumdisplay.php?fid=28) on the forums.

You can read the [user guide](https://codeigniter.com/user_guide/)
corresponding to the latest version of the framework.

## Server Requirements

PHP version 8.2 or higher is required, with the following extensions installed:

- [intl](http://php.net/manual/en/intl.requirements.php)
- [mbstring](http://php.net/manual/en/mbstring.installation.php)

> [!WARNING]
> - The end of life date for PHP 7.4 was November 28, 2022.
> - The end of life date for PHP 8.0 was November 26, 2023.
> - The end of life date for PHP 8.1 was December 31, 2025.
> - If you are still using below PHP 8.2, you should upgrade immediately.
> - The end of life date for PHP 8.2 will be December 31, 2026.

Additionally, make sure that the following extensions are enabled in your PHP:

- json (enabled by default - don't turn it off)
- [mysqlnd](http://php.net/manual/en/mysqlnd.install.php) if you plan to use MySQL
- [libcurl](http://php.net/manual/en/curl.requirements.php) if you plan to use the HTTP\CURLRequest library
