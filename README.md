# Together in Council Meeting Management System

A comprehensive LAMP (Linux, Apache, MySQL, PHP) stack application for managing governance boards, board members, meetings, agendas, minutes, and resolutions.

**Developing:** `docker compose up -d` gives you a local copy on http://localhost:8080; `docker compose exec app scripts/test.sh` runs the tests. Changes reach production only through a tested PR, staging and an approval — see [DEPLOYMENT.md](DEPLOYMENT.md).

## Features

- **Meeting Type Management**: Manage multiple meeting types (e.g., Standing Committee, Presbytery in Council, PRC, RPC, Workshop)
- **Board Members**: Track board members with roles per meeting type, status, and contact information. Members can belong to multiple meeting types with different roles in each.
- **Meetings**: Schedule and manage board meetings with various meeting types
- **Agendas**: 
  - Create and manage meeting agendas with items, presenters, and duration
  - **Agenda Templates**: Define default agenda items per meeting type that auto-populate new meetings
  - **Drag-and-drop reordering**: Reorder agenda items by dragging or using up/down arrow buttons
  - **Automatic item numbering**: Items are automatically numbered `SHORTCODE.YY.MM.NN` (or `YY.MM.NN` when the meeting type has no shortcode)
  - **Document links**: Link SharePoint documents to agenda items
- **Attendees**: Track meeting attendance and participation
- **Minutes**: Create, review, and approve meeting minutes
  - **Minutes Comments**: Add detailed comments to individual agenda items within meeting minutes
- **Resolutions**: Manage board resolutions with voting records and status
- **Document Management**: Documents are stored in SharePoint and linked to meetings / agenda items (no local file storage)
- **PDF Exports**: 
  - Export agendas as HTML or PDF
  - **Logo support**: Add your organization logo to PDF exports
  - **Meeting Notices**: Generate meeting notices as HTML or PDF for participant distribution
- **Two-Factor Authentication**: TOTP-based 2FA with authenticator app support and backup codes
- **Password Reset**: Email-based password reset with CSRF protection
- **Dashboard**: Overview of key statistics and upcoming events

## Requirements

- Linux operating system
- Apache web server (2.4+)
- MySQL/MariaDB (5.7+ or 10.2+)
- PHP 8.0+ (tested on 8.3; the code uses PHP 8 functions such as `str_contains()`)
- PHP extensions: PDO, PDO_MySQL, JSON

## Installation

### 1. Clone or Download the Project

```bash
cd /var/www/html
# or your Apache document root
git clone <repository-url> board
cd board
```

### 2. Set Permissions

```bash
chmod 755 .
chmod -R 755 api config assets
```

### 3. Database Setup

Create the MySQL database and user:

```bash
mysql -u root -p
```

In MySQL console:

```sql
CREATE DATABASE governance_board CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'board_user'@'localhost' IDENTIFIED BY 'your_secure_password';
GRANT ALL PRIVILEGES ON governance_board.* TO 'board_user'@'localhost';
FLUSH PRIVILEGES;
EXIT;
```

Import the database schema:

```bash
mysql -u board_user -p governance_board < database/schema.sql
```

### 4. Configure Database Connection

Edit `config/database.php` and update the database credentials:

```php
define('DB_HOST', 'localhost');
define('DB_NAME', 'governance_board');
define('DB_USER', 'board_user');
define('DB_PASS', 'your_secure_password');
```

### 4.5. Configure Logo (Optional)

Edit `config/config.php` to add your organization logo to PDF exports:

```php
define('LOGO_PATH', __DIR__ . '/../assets/images/logo.png');
define('LOGO_URL', 'assets/images/logo.png');
define('LOGO_WIDTH', 60); // Width in mm for PDF, px for HTML
define('LOGO_HEIGHT', 0);  // Height (0 = auto)
```

Place your logo file at `assets/images/logo.png` (or update the path accordingly).

### 4.6. Configure Email/SMTP (Required for Password Reset)

Edit `config/config.php` and configure SMTP settings for password reset and email notifications:

```php
define('SMTP_HOST', 'mail.example.com');           // Mail server address
define('SMTP_PORT', 587);                          // 587 for TLS, 465 for SSL, 25 for none
define('SMTP_USERNAME', 'your_email@example.com'); // SMTP username
define('SMTP_PASSWORD', 'your_password');          // SMTP password (use app-specific password for Gmail/Outlook/Zoho)
define('SMTP_FROM_EMAIL', 'your_email@example.com'); // Sender email address
define('SMTP_FROM_NAME', APP_NAME);                // Sender display name
define('SMTP_ENCRYPTION', 'tls');                  // 'tls', 'ssl', or '' for none
```

**Common SMTP Configurations:**
- **TLS (port 587)**: Standard secure connection, recommended for most providers
- **SSL (port 465)**: Secure connection with SSL wrapper
- **None (port 25)**: Unencrypted connection, use only on trusted networks

**Note on App-Specific Passwords:** Services like Gmail, Outlook, and Zoho require app-specific passwords instead of your account password. Generate these from your account security settings.

### 4.7. Generate CSRF Secret

For password reset security, generate a random CSRF secret:

```bash
php -r "echo bin2hex(random_bytes(32));"
```

Copy the output and update the CSRF_SECRET in `config/config.php`:

```php
define('CSRF_SECRET', 'paste_your_generated_secret_here');
```

### 5. Apache Configuration

#### Option A: Using Virtual Host (Recommended)

Create a virtual host configuration file:

```apache
<VirtualHost *:80>
    ServerName board.local
    DocumentRoot /var/www/html/board
    
    <Directory /var/www/html/board>
        Options Indexes FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>
    
    ErrorLog ${APACHE_LOG_DIR}/board_error.log
    CustomLog ${APACHE_LOG_DIR}/board_access.log combined
</VirtualHost>
```

Enable the site and restart Apache:

```bash
sudo a2ensite board.conf
sudo systemctl restart apache2
```

Add to `/etc/hosts`:
```
127.0.0.1 board.local
```

#### Option B: Access via Document Root

If you placed the project in your Apache document root, access it directly:
- `http://localhost/board/`

### 6. PHP Configuration

Ensure PHP has the required extensions enabled. Check with:

```bash
php -m | grep -i pdo
```

If needed, install PHP extensions:

```bash
# Ubuntu/Debian
sudo apt-get install php-mysql php-pdo

# CentOS/RHEL
sudo yum install php-mysql php-pdo
```

### 7. Optional Features Setup

The following features require additional database migrations:

#### Two-Factor Authentication (2FA)

Enable TOTP-based two-factor authentication with authenticator apps and backup codes:

```bash
mysql -u board_user -p governance_board < database/migration_add_2fa.sql
```

For comprehensive 2FA setup and troubleshooting, see [2FA_README.md](2FA_README.md).

#### Password Reset System

Enable email-based password reset functionality (requires email configuration from step 4.6):

```bash
mysql -u board_user -p governance_board < database/migration_add_password_reset.sql
```

#### Minutes Agenda Comments

Enable per-agenda-item comments within meeting minutes for detailed record-keeping:

```bash
mysql -u board_user -p governance_board < database/migration_add_minutes_comments.sql
```

#### Resolutions Register, Action Items and the Assistant Role

```bash
mysql -u board_user -p governance_board < database/migration_add_resolution_category.sql
mysql -u board_user -p governance_board < database/migration_add_action_items.sql
mysql -u board_user -p governance_board < database/migration_add_assistant_role.sql
```

- **Resolutions** (`resolutions.php`): every resolution across all meetings, filed under categories, exportable as a printable/PDF page or a Word document.
- **Action Items** (`action_items.php`, and an Action Items tab on each meeting): follow-up tasks with an owner, due date and status. Clerks and Admins manage them; members can update the status of items assigned to them (their login must be linked to their member record).
- **Assistant role**: for an automated helper such as Claude connecting with an API key. It can read everything, file resolutions under categories, manage action items, draft minutes while they are still Draft (it cannot change their status or approve them), and propose agenda items for clerk review via Submit Item. It cannot create or change meetings, agendas, attendance or resolutions, or delete anything.

To give Claude (for example a Claude Code session) access:

1. In **Users**, create a user (e.g. `claude`) with the **Assistant** role.
2. On the server: `php database/generate_api_key.php claude "Claude assistant"`. The key is shown once.
3. Give the key to the Claude session as a secret (for Claude Code on the web: the environment's settings, as `BOARD_API_KEY`), and allow the board's domain in its network settings. Don't paste it into a chat.

#### In-app Claude suggestions (optional)

"✨ Suggest categories" on the Resolutions page and "✨ Suggest with Claude" on a meeting's Action Items tab ask Claude for suggestions, which you review and edit before anything is saved. Only the usernames in `CLAUDE_ALLOWED_USERS` in `config/config.php` see these buttons (default: `jacob`).

1. In the app folder on the server: `composer require anthropic-ai/sdk guzzlehttp/guzzle`. Install both in one command: if there is no `composer.json` yet, Composer creates one from whatever you name.
2. Set the API key from the [Claude Console](https://platform.claude.com/) in the web server's environment, e.g. in the Apache vhost: `SetEnv ANTHROPIC_API_KEY sk-ant-...` (or for PHP-FPM, `env[ANTHROPIC_API_KEY] = ...` in the pool config), then reload Apache/PHP-FPM. Setting `ANTHROPIC_API_KEY` in `config/config.php` also works, but keep a real key out of git.
3. The server needs outbound HTTPS to `api.anthropic.com`.

Each suggestion is one API call billed to that key: up to 100 resolutions per category request, one meeting per action-items request.

### 8. Verify Installation

1. Open your browser and navigate to the application URL
2. You should see the dashboard
3. A sample committee should already be created with test data

## Project Structure

```
board/
├── api/                         # API endpoints
│   ├── agenda.php               # Agenda items CRUD (includes reordering)
│   ├── agenda_templates.php     # Agenda templates for meeting types
│   ├── attendees.php            # Meeting attendees CRUD
│   ├── committee_members.php    # Committee member associations
│   ├── committees.php           # Committee management
│   ├── dashboard.php            # Dashboard statistics
│   ├── documents.php            # Document links (SharePoint)
│   ├── download.php             # Document download endpoint
│   ├── meeting_type_members.php # Meeting type membership management
│   ├── meeting_types.php        # Meeting type CRUD
│   ├── meetings.php             # Meetings CRUD
│   ├── members.php              # Board members CRUD
│   ├── minutes.php              # Meeting minutes CRUD
│   ├── minutes_comments.php     # Minutes agenda comments
│   ├── organizations.php        # Organization management
│   ├── password_reset.php       # Password reset API
│   ├── resolutions.php          # Resolutions CRUD
│   ├── users.php                # User management
│   └── view_pdf.php             # PDF viewer endpoint
├── assets/                      # Frontend assets
│   ├── css/
│   │   ├── pdf.css              # PDF export styles
│   │   └── style.css            # Main stylesheet
│   ├── images/                  # Images (logo, etc.)
│   └── js/
│       └── app.js               # JavaScript utilities
├── config/                      # Configuration files
│   ├── auth.php                 # Authentication functions
│   ├── config.php               # App configuration
│   ├── database.php             # Database connection
│   ├── email.php                # Email configuration and functions
│   └── twofactor.php            # 2FA configuration
├── database/                    # Database files
│   ├── schema.sql               # Database schema (current complete version)
│   ├── fix_role_enum.php        # Helper script for role enum fixes
│   └── migration_*.sql          # Database migration scripts (incremental updates)
├── export/                      # Export functionality
│   ├── agenda.php               # HTML agenda export
│   ├── agenda_pdf.php           # Combined PDF agenda export
│   ├── minutes.php              # Minutes export
│   ├── notice.php               # Meeting notice HTML export
│   └── notice_pdf.php           # Meeting notice PDF export
├── libs/                        # Third-party libraries
│   ├── phpqrcode/               # QR code generation library for 2FA
│   └── other/                   # Additional utility libraries
├── documents.php                # Documents management page
├── forgot_password.php          # Password reset request page
├── index.php                    # Dashboard page
├── login.php                    # Login page
├── logout.php                   # Logout handler
├── members.php                  # Board members page
├── meetings.php                 # Meetings page
├── reset_password.php           # Password reset completion page
├── resolutions.php              # Resolutions page
├── setup_2fa.php                # 2FA setup page
├── users.php                    # User management page
├── verify_2fa.php               # 2FA verification page
├── .htaccess                    # Apache configuration
├── .github/                     # GitHub configuration
│   └── copilot-instructions.md  # AI coding agent guidelines
└── README.md                    # This file
```

## Usage

### Getting Started

1. **Select or Create a Meeting Type**: Use the meeting type selector on the dashboard
2. **Add Board Members**: Navigate to Board Members and add your board members. You can assign members to multiple meeting types, each with their own role.
3. **Set Up Agenda Templates** (Optional): Click "Manage Agenda Template" to define default agenda items (e.g., Call to Order, Approval of Minutes) that auto-populate new meetings
4. **Schedule Meetings**: Go to Meetings and create your first board meeting (check "Apply default agenda template" to use your template)
5. **Create Agenda**: 
   - Add agenda items to your meetings
   - Reorder items by dragging them or using the up/down arrow buttons
   - Link SharePoint documents to agenda items
6. **Track Attendance**: Add attendees and mark their attendance status
7. **Record Minutes**: Create meeting minutes after the meeting
8. **Manage Resolutions**: Record resolutions and voting outcomes
9. **Export Documents**: Export agendas, notices, and minutes as HTML or PDF

### Key Features

- **Dashboard**: Provides an overview of active members, upcoming meetings, pending resolutions, and draft minutes
- **Board Members**: Manage member profiles with roles (Chair, Deputy Chair, Secretary, Treasurer, Member, Ex-officio) across multiple meeting types
- **Meetings**: Full meeting lifecycle management from scheduling to completion
- **Agenda Management**: 
  - Organize meeting agendas with items, presenters, and time allocations
  - **Agenda Templates**: Define default agenda items per meeting type for quick meeting setup
  - Drag-and-drop or button-based reordering of agenda items
  - Automatic item numbering (`SHORTCODE.YY.MM.NN`, or `YY.MM.NN` without a shortcode)
  - SharePoint document links on agenda items
- **Minutes Management**: 
  - Create, review, approve, and publish meeting minutes
  - **Item-Specific Comments**: Add detailed comments to individual agenda items within minutes
  - Export minutes with all comments and decisions
- **Meeting Notices**: Generate HTML or PDF meeting notices for participant distribution with meeting details, date/time, location, virtual links, and status
- **PDF Exports**: 
  - Export agendas as HTML (print-friendly) or PDF
  - Custom logo support in all PDF exports
- **Resolutions**: Track board resolutions with voting records and status

## API Endpoints

All API endpoints return JSON and support standard HTTP methods (GET, POST, PUT, DELETE).

### API Authentication

All API endpoints use session-based authentication with secure httponly cookies. Session IDs are regenerated on login to prevent session fixation attacks. Authenticated requests include the session cookie. State-changing requests (POST/PUT/DELETE) made with a session cookie must come from the site itself (the `Origin` / `Sec-Fetch-Site` headers are checked in `requireAuth()`); no CORS headers are sent, so other sites can't call the API in a user's name. Non-browser clients use an `X-API-Key` header instead.

### Error Responses

API errors return JSON with the following format:

```json
{
  "error": true,
  "message": "Description of the error"
}
```

HTTP status codes used:
- **200** - Success
- **400** - Bad request (missing or invalid parameters)
- **404** - Not found (resource doesn't exist)
- **500** - Server error

### Standard Endpoints

**Meeting Types:**
- `GET /api/meeting_types.php` - List all meeting types
- `GET /api/meeting_types.php?id={id}` - Get single meeting type
- `POST /api/meeting_types.php` - Create meeting type
- `PUT /api/meeting_types.php` - Update meeting type
- `DELETE /api/meeting_types.php` - Delete meeting type

**Meeting Type Members:**
- `GET /api/meeting_type_members.php?member_id={id}` - Get all meeting types for a member
- `GET /api/meeting_type_members.php?meeting_type_id={id}` - Get all members for a meeting type
- `POST /api/meeting_type_members.php` - Add member to meeting type
- `PUT /api/meeting_type_members.php` - Update member's role/status in meeting type
- `DELETE /api/meeting_type_members.php` - Remove member from meeting type

**Agenda Items:**
- `GET /api/agenda.php?meeting_id={id}` - Get all agenda items for a meeting
- `POST /api/agenda.php` - Create agenda item
- `POST /api/agenda.php` (with action=reorder) - Reorder agenda items in bulk
- `PUT /api/agenda.php` - Update agenda item
- `DELETE /api/agenda.php` - Delete agenda item

**Agenda Reordering Example:**
```json
POST /api/agenda.php
{
  "action": "reorder",
  "meeting_id": 12,
  "order": [45, 46, 44]
}
```

**Agenda Templates:**
- `GET /api/agenda_templates.php?meeting_type_id={id}` - Get agenda templates for a meeting type
- `POST /api/agenda_templates.php` - Create agenda template item
- `POST /api/agenda_templates.php` (action=reorder) - Reorder template items
- `PUT /api/agenda_templates.php` - Update template item
- `DELETE /api/agenda_templates.php` - Delete template item

**Documents:**
- `GET /api/documents.php?agenda_item_id={id}` - Get documents for an agenda item
- `GET /api/documents.php?meeting_id={id}` - Get documents for a meeting
- `POST /api/documents.php` - Create document using `sharepoint_url` (HTTPS SharePoint link)
- `GET /api/view_pdf.php?id={id}` - Redirect to document SharePoint URL
- `GET /api/download.php?id={id}` - Redirect to document SharePoint URL

**Minutes Comments:**
- `GET /api/minutes_comments.php?meeting_id={id}` - Get all comments for a meeting's minutes
- `GET /api/minutes_comments.php?agenda_item_id={id}` - Get comments for a specific agenda item
- `POST /api/minutes_comments.php` - Add comment to agenda item in minutes
- `PUT /api/minutes_comments.php` - Update a comment
- `DELETE /api/minutes_comments.php` - Delete a comment by `id`, or by `minutes_id` + `agenda_item_id`

**Other Endpoints:**
Similar endpoints exist for members, meetings, attendees, minutes, resolutions, users, and organizations. All support GET (list/retrieve), POST (create), PUT (update), and DELETE operations where applicable.

## Configuration

### Logo Configuration

To add your organization logo to PDF exports, edit `config/config.php`:

```php
// Logo settings for PDF exports
define('LOGO_PATH', __DIR__ . '/../assets/images/logo.png');  // Absolute file path
define('LOGO_URL', 'assets/images/logo.png');                  // Web-accessible URL
define('LOGO_WIDTH', 60);  // Width in mm (PDF) or px (HTML)
define('LOGO_HEIGHT', 0);  // Height (0 = auto)
```

Place your logo file at the specified path. Supported formats: PNG, JPG, JPEG, GIF.

### Document Link Configuration

Document records now use SharePoint links instead of local uploads.

- `POST /api/documents.php` expects JSON with `sharepoint_url`.
- `sharepoint_url` must be a valid HTTPS SharePoint URL.
- Download/view endpoints redirect users to SharePoint.

## Authentication

The system includes session-based authentication with role-based access control.

### Default Admin Account

After installation, log in with:
- **Username:** `admin`
- **Password:** `changeme123`

You will be asked to choose a new password straight away - every page redirects to `change_password.php` until you do. The same happens for anyone whose password an admin has set.

### Security controls

- **Passwords**: at least 12 characters, not containing the username, and not in the Have I Been Pwned breach corpus (checked by k-anonymity range lookup; skipped if the server can't reach the API - set `PASSWORD_BREACH_CHECK` to `false` to turn it off).
- **Throttling** (`auth_attempts` table): 10 failed sign-ins per account or 50 per client IP in 15 minutes; 5 wrong 2FA codes per user in 15 minutes; 3 password reset emails per address (10 per IP) per hour. Behind Cloudflare set `TRUSTED_CLIENT_IP_HEADER` to `HTTP_CF_CONNECTING_IP` (only if the origin isn't reachable directly), otherwise all visitors share Cloudflare's IPs for the per-IP limits.
- **Sessions** are re-checked against the `users` row on every request: deactivating or deleting a user, or changing their role, applies immediately; a password change/reset or disabling 2FA signs out the user's other sessions.
- **2FA**: codes can't be reused, disabling needs the password and a current code, backup codes are stored with `password_hash()`, and the TOTP secret can be encrypted at rest with `TWOFACTOR_ENCRYPTION_KEY`.
- **Document links**: set `SHAREPOINT_TENANTS` to your tenant name(s) so links can only point at your own SharePoint.
- **Contact details**: Viewers and the Assistant role see members' names but not their email addresses or phone numbers (`view_member_contacts`).

### User Roles

| Role | Permissions |
|------|-------------|
| **Admin** | Full access: manage users, members, meeting types, delete anything |
| **Clerk** | Manage meetings, agendas, minutes, attendees, documents, resolutions |
| **Member** | View all, edit own attendance, limited writes |
| **Viewer** | Read-only access to all data |

### Adding Users

1. Log in as Admin
2. Navigate to Users page
3. Click "+ Add User"
4. Fill in username, password, email, and select a role
5. Optionally link the user to a board member

### Authentication Endpoints

- `login.php` - Login page
- `logout.php` - Logout and redirect to login
- `api/users.php` - User management API (Admin only)

## Security Considerations

1. **Change Default Admin Password**: Log in and change the default admin password immediately
2. **Change Database Passwords**: Update database credentials in `config/database.php`
3. **File Permissions**: Ensure sensitive files are not publicly accessible
4. **HTTPS**: Use HTTPS in production environments
5. **Input Validation**: All user inputs are sanitized through PDO prepared statements
6. **SQL Injection**: Protected by PDO prepared statements
7. **XSS Protection**: Output is escaped in the frontend
8. **Document Link Security**: SharePoint URLs are validated server-side for HTTPS SharePoint domains
9. **Session Security**: Sessions use httponly cookies and regenerate IDs on login
10. **CSRF Protection**: Login form includes CSRF token validation

## Troubleshooting

### Database Connection Errors

- Verify database credentials in `config/database.php`
- Ensure MySQL service is running: `sudo systemctl status mysql`
- Check database exists: `mysql -u root -p -e "SHOW DATABASES;"`

### Permission Errors

- Ensure Apache user (www-data) has read access to files

### PHP Errors / Viewing the Error Log

When something fails, users see a message like *"Failed to save (error reference 3fa9c01b)"*. The detail behind that reference is in the PHP error log. View it on the server with `scripts/logs.sh` (read-only; prefix with `sudo` if the log belongs to root/adm):

```bash
scripts/logs.sh                    # last 50 lines
scripts/logs.sh -r 3fa9c01b        # look up a reference a user reported (also searches rotated logs)
scripts/logs.sh -f                 # watch new errors live while reproducing a problem
scripts/logs.sh -g 'agenda|minutes' -n 200   # filter by pattern
scripts/logs.sh -s                 # most frequent messages, grouped
scripts/logs.sh -L                 # which log files it found
scripts/logs.sh -l /path/to/log    # read a specific file
```

It looks for the log in this order: `-l` / `$BOARD_ERROR_LOG`; `APP_ERROR_LOG` from `config/config.php` (point it at the live install with `-d /path/to/live`); PHP's `error_log` setting; the vhost log above (`/var/log/apache2/board_error.log`); then the default Apache/PHP-FPM logs.

**Dedicated log file (optional, recommended):** to keep this app's errors separate from everything else on the server, set `APP_ERROR_LOG` in the live `config/config.php` to a file **outside the docroot** that the web server can write:

```bash
sudo mkdir -p /var/log/board
sudo touch /var/log/board/php_errors.log
sudo chown www-data:adm /var/log/board/php_errors.log && sudo chmod 640 /var/log/board/php_errors.log
```

```php
define('APP_ERROR_LOG', '/var/log/board/php_errors.log');
```

Then `scripts/logs.sh -d /path/to/live` reads it directly. Add it to logrotate if the site is busy.

### Cannot Set Role as "Deputy Chair"

If you're unable to set a member's role to "Deputy Chair" or "Ex-officio", your database schema may need updating. Run one of these:

**Option 1: PHP Script (Recommended)**
```bash
php database/fix_role_enum.php
```

**Option 2: SQL Migration**
```bash
mysql -u root -p governance_board < database/migration_add_deputy_chair.sql
```

**Option 3: Manual SQL**
```sql
USE governance_board;
ALTER TABLE board_members 
MODIFY COLUMN role ENUM('Chair', 'Deputy Chair', 'Secretary', 'Treasurer', 'Member', 'Ex-officio') 
DEFAULT 'Member';
```

### 404 Errors

- Verify `.htaccess` is present and enabled
- Check Apache `AllowOverride All` is set
- Ensure mod_rewrite is enabled: `sudo a2enmod rewrite`

### Email Not Sending

If password reset emails or other notifications aren't being sent:
- Verify SMTP configuration in `config/config.php` with correct SMTP_HOST, SMTP_PORT, SMTP_USERNAME, SMTP_PASSWORD
- Confirm username and password are correct for your email provider
- Verify port and encryption type match your email provider (587 for TLS, 465 for SSL, 25 for none)
- Check that your server's network allows outbound SMTP connections
- Review email provider's firewall/security rules to ensure connections from your server are allowed

### Document Link Issues

If a document link is rejected or won't open:
- Documents are SharePoint links, not uploads - paste an `https://<tenant>.sharepoint.com/...` URL
- If `SHAREPOINT_TENANTS` is set in `config/config.php`, the link's tenant must be on that list
- Check the user opening it has access to the file in SharePoint itself (the app only redirects)

### 2FA QR Code Not Displaying

If the QR code doesn't appear during 2FA setup:
- Verify `libs/phpqrcode.php` exists (the QR code is rendered inline as an SVG by `renderQrCodeSvg()` in `config/twofactor.php` - the secret never goes into a URL)
- Check PHP error logs for QR generation errors
- Use the manual secret key entry option as an alternative (shown below the QR code)
- Verify your authenticator app supports manual key entry (all major apps do)

## Development

### Adding New Features

1. Create API endpoint in `api/` directory
2. Add frontend page or extend existing pages
3. Update database schema if needed
4. Test thoroughly

### Database Migrations

When making schema changes:
1. Backup database: `mysqldump -u user -p governance_board > backup.sql`
2. The `database/schema.sql` file contains the complete current database schema
3. Migration files in the `database/` directory provide incremental updates for upgrading from older versions

**Applying a Migration:**
```bash
mysql -u board_user -p governance_board < database/migration_name.sql
```

**Available Migrations (by category):**

*Authentication:*
- `migration_add_2fa.sql` - Adds TOTP-based two-factor authentication
- `migration_add_password_reset.sql` - Adds password reset functionality
- `migration_add_users.sql` - Adds user management system
- `migration_fix_users_table.sql` - Updates user table schema

*Agenda Features:*
- `migration_add_agenda_templates.sql` - Adds agenda templates per meeting type
- `migration_add_item_number.sql` - Adds automatic item numbering (YY.MM.SEQ format)
- `migration_add_parent_to_agenda.sql` - Adds hierarchical agenda items (sub-items)
- `migration_add_agenda_item_to_documents.sql` - Links documents to agenda items
- `migration_remove_local_document_storage.sql` - Drops the legacy local-upload columns and makes `sharepoint_url` required (review the rows it lists first)

*Meeting Management:*
- `migration_committees_to_meeting_types.sql` - Migrates from committees to meeting types
- `migration_add_minutes_comments.sql` - Adds per-item comments in minutes
- `migration_add_deputy_chair.sql` - Adds "Deputy Chair" role option

*Schema Updates:*
- `migration_organizations_to_committees.sql` - Reorganizes organization/committee structure
- `migration_rename_pic_to_presbytery_in_council.sql` - Renames "PiC" to "Presbytery in Council"
- `migration_remove_agenda_status.sql` - Removes deprecated agenda status field
- `migration_update_resolutions_schema.sql` - Updates resolutions table structure
- `migration_fix_role_enum.sql` - Fixes role enum constraints

For new installations, import `database/schema.sql` directly. For upgrades from older versions, review the migration history and apply needed migrations in order.

## License

This project is open source and available for use and modification.

## Support

For issues, questions, or contributions, please refer to the project repository.

## Changelog

### Version 1.3.0
- **Two-Factor Authentication (2FA)**: TOTP-based authentication using any authenticator app (Google Authenticator, Authy, Microsoft Authenticator, 1Password, etc.), QR code generation for easy setup, 10 one-time backup codes for account recovery
- **Password Reset System**: Email-based password reset with secure tokens and CSRF protection, configurable token expiration
- **Email Integration**: Full SMTP configuration support, HTML email templates for password reset and notifications, sendEmail helper functions for future integrations
- **Session Security**: Enhanced session handling with httponly cookies, HTTPS detection for proxy environments (Cloudflare compatibility), session ID regeneration on login

### Version 1.2.5
- **Minutes Agenda Comments**: Add detailed comments to individual agenda items within meeting minutes, separate from general meeting notes, comments included in minute exports and PDFs

### Version 1.2.0
- **Agenda Templates**: Define default agenda items per meeting type that auto-populate when creating new meetings
- **Edit Resolutions from Minutes**: Edit resolutions directly from the Minutes tab
- **Meeting Notice Exports**: Generate meeting notices as HTML or PDF with meeting details, date/time, location, virtual links, and status

### Version 1.1.0
- **Agenda Item Reordering**: Drag-and-drop and up/down arrow buttons for reordering agenda items
- **Automatic Item Numbering**: Agenda items automatically numbered in YY.MM.SEQ format
- **PDF Document Attachments**: Support for attaching PDF documents to agenda items (PDF-only for agenda attachments)
- **Combined PDF Exports**: Export agendas as combined PDF with attached documents merged
- **Logo Support**: Add organization logo to PDF exports
- **Meeting Types**: Migrated from committees to meeting types for better flexibility
- **Enhanced Document Management**: Improved file lookup and PDF viewing capabilities

### Version 1.0.0
- Initial release
- Organization management
- Board member management
- Meeting scheduling and management
- Agenda management
- Attendance tracking
- Minutes creation and approval
- Resolution management
- Dashboard with statistics

## Additional Documentation

For more detailed information about specific features and configurations, refer to these additional documentation files:

- **[2FA_README.md](2FA_README.md)** - Comprehensive guide to setting up and troubleshooting Two-Factor Authentication
- **[MIGRATION_GUIDE.md](MIGRATION_GUIDE.md)** - Step-by-step instructions for upgrading from older versions
- **[VERIFICATION_REPORT.md](VERIFICATION_REPORT.md)** - Database schema verification and integrity checks
- **[userguide.md](userguide.md)** - Complete end-user manual with step-by-step instructions for all features

