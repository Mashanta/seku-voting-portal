SEKU Voting Portal — updated source export

This ZIP contains application source and setup documentation only. It deliberately
excludes the SQLite database, student roster and academic results, candidate photos,
uploaded SQL data, Composer vendor files, environment secrets, and Git history.
Keep any separately exported university records private and share them only with
authorized staff.

The Composer manifests and reviewed Constitution reference PDF are included. The
older root-level seku_voting.sql was intentionally omitted because it contains
DROP TABLE statements and is not a safe application seed. Do not run it against a
populated MySQL database.

The Constitution PDF is included as a reference at docs/SEKUSA_Constitution_2023.pdf.
It has not been published into the portal's current-year Constitution library; an
administrator must upload the approved current-year copy from the dashboard.
The PDF cover identifies an August 2023 version, while some page footers retain
March 2017 wording. Confirm the approved edition before publishing it.

Each semester is four calendar months. The admin calendar calculates both end
dates and the second-semester start from the first-semester start. The portal
schedules nominations, campaigns, voting, and results in Semester 1 as requested.
The supplied August 2023 Constitution places some SGC activities in Semester 2;
upload a formally amended Constitution before using the changed schedule officially.

Candidate eligibility and first approval remain automatic and rules-based. After the
system approves an applicant, the Chief Registrar can confirm the application or
reject it with a required reason before voting starts. If no rejection is made, the
election continues normally. The local machine-learning feature is a separate, advisory
data-quality review. It scores aggregate department rates only (missing contact
details, missing published results, and unknown registration status); it does not
read individual student rows or influence eligibility, votes, candidate approval,
or results. It needs at least eight departments with five or more students each.
The database does not currently contain every fact needed to verify all Constitution
Articles 12–13 requirements, including remaining units, geographical region, prior
warnings or convictions, and previous committee service.

Session 1 delegates apply through their home department and appear on every
department ballot within that school. Each department counts votes and records
up to three winners independently. One candidate may win seats in multiple
same-school department ballots. The Department of Science and Computing uses
catalog prefix G128. Historical G126/G127 student admission numbers are preserved
so existing sign-ins continue.

Setup:
1. Install PHP 8.2+, Composer, PDO SQLite, Python 3.11+, and pip (or uv).
2. Run: composer install --no-dev --prefer-dist --no-interaction --no-progress
3. Install ML dependencies: python3 -m pip install -r requirements.txt (or uv sync).
4. Configure SESSION_SECRET, ADMIN_USERNAME, and ADMIN_PASSWORD through a secrets
   manager or protected environment settings. Do not store them in this archive.
5. Start with: php -d upload_max_filesize=25M -d post_max_size=27M -S 0.0.0.0:5000 -t .
6. The first visit creates an empty student database, the school/department catalog,
   and a starter election. The ZIP deliberately includes no student database,
   academic roster, candidate photos, SQL dump, or administrator credentials.
7. To import school data, first confirm its schema and mapping with authorized staff.
   The app accepts an explicitly configured, app-compatible MySQL INSERT export at
   SEKU_INITIAL_DATA_SQL; it does not connect directly to an arbitrary live database.
   Do not point it at an unreviewed dump or include a school data export in this ZIP.

Set SEKU_SQLITE_PATH to choose a different local SQLite file. Synthetic demo
transcripts are disabled by default; SEKU_ENABLE_DEMO_TRANSCRIPTS=1 is for testing
only. Administrator access remains unavailable until the two admin environment
values are configured. The active project database is not part of this ZIP.
Semester dates are entered by the Chief Registrar in the portal for the active year.
