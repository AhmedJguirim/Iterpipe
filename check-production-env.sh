#!/usr/bin/env bash
# Flags insecure settings in the .env of a production server.
#
# Usage:      ./check-production-env.sh [directory]     (default: current directory)
# Reads:      <directory>/.env, and when present <directory>/.env.example, <directory>/.git, <directory>/vendor
# Output:     one line per finding, "FAIL  ..." or "WARN  ...", then a summary line
# Exit code:  0 no failure (warnings allowed), 1 at least one failure, 2 no .env file or .env not readable
# Secrets:    the values of APP_KEY, APP_PREVIOUS_KEYS, DB_PASSWORD, RESEND_WEBHOOK_SECRET and
#             REDIS_PASSWORD, MAIL_PASSWORD, MAIL_SECONDARY_PASSWORD, MAIL_URL, RESEND_API_KEY, POSTMARK_API_KEY and
#             AWS_SECRET_ACCESS_KEY are never printed. The .env file is read as text, never sourced.
set -u

dir=${1:-.}
env_file="$dir/.env"
example_file="$dir/.env.example"
failures=0
warnings=0

env_value() {
    local file=$1 key=$2 line value
    line=$(grep -E "^[[:space:]]*(export[[:space:]]+)?${key}[[:space:]]*=" "$file" 2>/dev/null | tail -n 1)
    if [ -z "$line" ]; then
        return 1
    fi
    value=${line#*=}
    value="${value#"${value%%[![:space:]]*}"}"
    case $value in
        \"*) value=${value#\"}; value=${value%%\"*} ;;
        \'*) value=${value#\'}; value=${value%%\'*} ;;
        *) value=${value%%[[:space:]]#*}; value="${value%"${value##*[![:space:]]}"}" ;;
    esac
    printf '%s' "$value"
}

is_off() {
    case $(printf '%s' "${1-}" | tr '[:upper:]' '[:lower:]') in
        ''|false|'(false)'|0|null|'(null)'|empty|'(empty)') return 0 ;;
        *) return 1 ;;
    esac
}

fail() {
    printf 'FAIL  %s\n' "$1"
    failures=$((failures + 1))
}

warn() {
    printf 'WARN  %s\n' "$1"
    warnings=$((warnings + 1))
}

lower() {
    printf '%s' "${1-}" | tr '[:upper:]' '[:lower:]'
}

trim() {
    local value=${1-}
    value="${value#"${value%%[![:space:]]*}"}"
    value="${value%"${value##*[![:space:]]}"}"
    printf '%s' "$value"
}

value_or_default() {
    local value
    if value=$(env_value "$env_file" "$1"); then
        printf '%s' "$value"
        return 0
    fi
    printf '%s' "$2"
}

is_set() {
    env_value "$env_file" "$1" >/dev/null
}

list_has_item() {
    local list=$1 wanted=$2 item
    local IFS=','
    for item in $list; do
        if [ "$(trim "$item")" = "$wanted" ]; then
            return 0
        fi
    done
    return 1
}

echo "Checking $env_file"

if [ ! -f "$env_file" ]; then
    echo "FAIL  No .env file in $dir."
    exit 2
fi

if [ ! -r "$env_file" ]; then
    echo "FAIL  Cannot read $env_file."
    exit 2
fi

committed_keys=()
committed_passwords=()

add_committed() {
    local kind=$1 value=$2
    value=${value%$'\r'}
    value=$(trim "$value")
    case $value in
        \"*\") value=${value#\"}; value=${value%\"} ;;
        \'*\') value=${value#\'}; value=${value%\'} ;;
    esac
    if [ -z "$value" ]; then
        return 0
    fi
    if [ "$kind" = key ]; then
        committed_keys+=("$value")
        return 0
    fi
    committed_passwords+=("$value")
}

if [ -f "$example_file" ] && [ ! -r "$example_file" ]; then
    warn "Cannot read $example_file: keys committed in it are not checked."
fi

if [ -f "$example_file" ]; then
    add_committed key "$(env_value "$example_file" APP_KEY)"
    add_committed password "$(env_value "$example_file" DB_PASSWORD)"
fi

if [ -d "$dir/.git" ] && command -v git >/dev/null 2>&1; then
    abs_dir=$(CDPATH= cd -- "$dir" && pwd -P)
    git_ceiling=${abs_dir%/*}
    if git_history=$(GIT_CEILING_DIRECTORIES="$git_ceiling" git -C "$dir" log -p --format= -- .env.example 2>/dev/null); then
        while IFS= read -r history_value; do
            add_committed key "$history_value"
        done < <(printf '%s\n' "$git_history" | sed -n 's/^[+-]APP_KEY=//p')
        while IFS= read -r history_value; do
            add_committed password "$history_value"
        done < <(printf '%s\n' "$git_history" | sed -n 's/^[+-]DB_PASSWORD=//p')
    else
        git_status=$?
        git_error=$(GIT_CEILING_DIRECTORIES="$git_ceiling" git -C "$dir" log -1 --format= -- .env.example 2>&1 >/dev/null | head -n 1)
        git_error=${git_error#fatal: }
        warn "Could not read the git history of .env.example (git: ${git_error:-exit code $git_status}): keys committed earlier are not checked."
    fi
fi

is_committed() {
    local kind=$1 value=$2 known
    if [ -z "$value" ]; then
        return 1
    fi
    if [ "$kind" = key ]; then
        for known in ${committed_keys[@]+"${committed_keys[@]}"}; do
            if [ "$known" = "$value" ]; then
                return 0
            fi
        done
        return 1
    fi
    for known in ${committed_passwords[@]+"${committed_passwords[@]}"}; do
        if [ "$known" = "$value" ]; then
            return 0
        fi
    done
    return 1
}

# 1
if is_set APP_ENV; then
    app_env=$(value_or_default APP_ENV production)
    if [ "$app_env" != "production" ]; then
        fail "APP_ENV is \"$app_env\", not \"production\": local mode opens the Horizon dashboard to everyone and relaxes the password rules."
    fi
fi

# 2
if ! is_off "$(value_or_default APP_DEBUG false)"; then
    fail "APP_DEBUG is on: error pages show stack traces and environment values. Set APP_DEBUG=false."
fi

# 3a, 3b
app_key=$(value_or_default APP_KEY "")
if [ -z "$app_key" ]; then
    fail "APP_KEY is empty. Run: php artisan key:generate"
elif is_committed key "$app_key"; then
    fail "APP_KEY is a key committed in .env.example (public repository). Generate a new one with php artisan key:generate and do not keep the old one in APP_PREVIOUS_KEYS."
fi

# 3c
previous_keys=$(value_or_default APP_PREVIOUS_KEYS "")
if [ -n "$previous_keys" ]; then
    previous_committed=0
    old_ifs=$IFS
    IFS=','
    for previous_key in $previous_keys; do
        if is_committed key "$(trim "$previous_key")"; then
            previous_committed=1
        fi
    done
    IFS=$old_ifs
    if [ "$previous_committed" = 1 ]; then
        fail "APP_PREVIOUS_KEYS contains a key committed in .env.example (public repository). Remove it."
    fi
fi

# 4a, 4b
db_password=$(value_or_default DB_PASSWORD "")
if is_off "$db_password"; then
    warn "DB_PASSWORD is empty: make sure the database only accepts local connections."
elif is_committed password "$db_password"; then
    fail "DB_PASSWORD is the password committed in .env.example (public repository). Change the database password."
fi

# 5a, 5b
app_url=$(value_or_default APP_URL "http://localhost")
case $(lower "$app_url") in
    https://*) ;;
    *)
        fail "APP_URL does not start with https:// (\"$app_url\"): cookies and signed download links need the public https address."
        ;;
esac
url_host=${app_url#*://}
url_host=${url_host%%/*}
url_host=${url_host%%\?*}
url_host=${url_host##*@}
case $url_host in
    \[*\]*) url_host=${url_host%%]*}] ;;
    *) url_host=${url_host%%:*} ;;
esac
url_host=$(lower "$url_host")
case $url_host in
    localhost|127.*|0.0.0.0|'[::1]'|*.test|*.local|*.localhost)
        warn "APP_URL points to a local address (\"$app_url\"): set the public address of the application."
        ;;
esac

# 6
if is_off "$(value_or_default SESSION_SECURE_COOKIE false)"; then
    fail "SESSION_SECURE_COOKIE is not true: the session cookie is also sent over plain http. Set SESSION_SECURE_COOKIE=true."
fi

# 7
if is_off "$(value_or_default SESSION_ENCRYPT false)"; then
    warn "SESSION_ENCRYPT is not true: session data is stored unencrypted. Set SESSION_ENCRYPT=true (everyone is logged out once)."
fi

# 8
if [ "$(lower "$(value_or_default LOG_LEVEL debug)")" = "debug" ]; then
    warn "LOG_LEVEL is debug: logs grow fast and can hold request details. Set LOG_LEVEL=warning."
fi

# 9
log_channel=$(value_or_default LOG_CHANNEL stack)
log_stack=$(value_or_default LOG_STACK single)
if [ "$log_channel" = "single" ] || { [ "$log_channel" = "stack" ] && list_has_item "$log_stack" single; }; then
    warn "The log file is never rotated (single channel). Set LOG_STACK=daily."
fi

# 10
if ! is_off "$(value_or_default RESEND_ROUTES true)" && is_off "$(value_or_default RESEND_WEBHOOK_SECRET "")"; then
    fail "POST /resend/webhook accepts unsigned requests: set RESEND_WEBHOOK_SECRET (Resend dashboard), or RESEND_ROUTES=false while no webhook is used."
fi

# 11
if is_off "$(value_or_default REDIS_PASSWORD "")"; then
    warn "REDIS_PASSWORD is empty: make sure Redis only listens on localhost or a private network."
fi

# 12
dev_packages=()
for dev_package in vendor/fruitcake/laravel-debugbar vendor/laravel/boost; do
    if [ -d "$dir/$dev_package" ]; then
        dev_packages+=("$dev_package")
    fi
done
if [ "${#dev_packages[@]}" -gt 0 ]; then
    dev_list=""
    for dev_package in "${dev_packages[@]}"; do
        dev_list="${dev_list:+$dev_list, }$dev_package"
    done
    fail "Development packages are installed ($dev_list). Deploy with: composer install --no-dev --optimize-autoloader"
fi

# 13
if env_mode=$(stat -c '%a' "$env_file" 2>/dev/null) && [ -n "$env_mode" ] && [ "${env_mode: -1}" != "0" ]; then
    warn ".env is readable by other users of the server (mode $env_mode). Run: chmod 600 .env"
fi

# 14
if [ "$(lower "$(value_or_default QUEUE_CONNECTION database)")" = "sync" ]; then
    fail "QUEUE_CONNECTION is sync: mails, imports and exports then run inside the web request and time out, and mail links follow the address the visitor typed. Set QUEUE_CONNECTION=redis."
fi
if [ "$(lower "$(value_or_default QUEUE_LONG_RUNNING_CONNECTION redis-long)")" = "sync" ]; then
    fail "QUEUE_LONG_RUNNING_CONNECTION is sync: imports and exports then run inside the web request and time out. Set QUEUE_LONG_RUNNING_CONNECTION=redis-long."
fi

# 15
if is_set TRUSTED_PROXIES; then
    proxy_items=()
    IFS=',' read -r -a proxy_items <<< "$(value_or_default TRUSTED_PROXIES "")"
    for proxy_item in ${proxy_items[@]+"${proxy_items[@]}"}; do
        proxy_item=$(trim "$proxy_item")
        case "$(lower "$proxy_item")" in
            '*'|'**'|remote_addr)
                fail "TRUSTED_PROXIES contains \"$proxy_item\", which the application ignores: list the addresses or ranges of your proxies, or remove the line when nginx runs on the same server."
                break
                ;;
        esac
    done
fi

# Checks the SMTP settings of a mailer whose variables start with the given prefix (MAIL or MAIL_SECONDARY).
check_smtp_settings() {
    local prefix=$1 host port tls_value tls_required
    host=$(value_or_default "${prefix}_HOST" 127.0.0.1)
    case $(lower "$host") in
        ''|localhost|127.*|0.0.0.0|::1|'[::1]'|*.test|*.local|*.localhost|mailpit)
            fail "${prefix}_HOST is \"$host\", a local address: mail would go to a local catcher such as Mailpit, not to your sending service. Set the SMTP host of your sending service."
            ;;
    esac
    if is_off "$(value_or_default "${prefix}_USERNAME" "")" || is_off "$(value_or_default "${prefix}_PASSWORD" "")"; then
        fail "${prefix}_USERNAME or ${prefix}_PASSWORD is empty: the sending service refuses unauthenticated mail. Set both from your sending service."
    fi
    port=$(value_or_default "${prefix}_PORT" 2525)
    case $(lower "$(value_or_default "${prefix}_REQUIRE_TLS" false)") in
        true|'(true)'|1|on|yes) tls_required=1 ;;
        *) tls_required=0 ;;
    esac
    if [ "$port" != "465" ] && [ "$(lower "$(value_or_default "${prefix}_SCHEME" "")")" != "smtps" ] && [ "$tls_required" = 0 ]; then
        fail "${prefix}_PORT is \"$port\" without TLS: mail and the SMTP password would cross the network unencrypted. Use port 465, or port 587 with ${prefix}_REQUIRE_TLS=true."
    fi
}

# Checks an optional budget: unset or off is fine, anything else must be a whole number.
check_optional_budget() {
    local variable=$1 window=$2 value
    value=$(value_or_default "$variable" 0)
    if ! is_off "$value"; then
        case $value in
            *[!0-9]*) fail "$variable is \"$value\", not a whole number: the app reads it as no $window budget. Set a whole number below the sending service's $window quota, or 0 when it has none." ;;
        esac
    fi
}

# 16
mailer=$(lower "$(value_or_default MAIL_MAILER log)")
case $mailer in
    log|array|'')
        fail "MAIL_MAILER is \"$mailer\": no mail leaves the server (password resets, invitations, alerts). Set MAIL_MAILER=smtp with your sending service, or its API mailer (resend, postmark, ses)."
        ;;
    smtp)
        if ! is_off "$(value_or_default MAIL_URL "")"; then
            fail "MAIL_URL is set: it overrides MAIL_HOST, MAIL_PORT and the credentials and cannot be checked. Remove it and set MAIL_HOST, MAIL_PORT, MAIL_USERNAME and MAIL_PASSWORD."
        else
            check_smtp_settings MAIL
        fi
        ;;
    resend)
        if is_off "$(value_or_default RESEND_API_KEY "")"; then
            fail "MAIL_MAILER is resend but RESEND_API_KEY is empty: no mail can be sent. Set it from your sending service."
        fi
        ;;
    postmark)
        if is_off "$(value_or_default POSTMARK_API_KEY "")"; then
            fail "MAIL_MAILER is postmark but POSTMARK_API_KEY is empty: no mail can be sent. Set it from your sending service."
        fi
        ;;
    ses|ses-v2)
        if is_off "$(value_or_default AWS_ACCESS_KEY_ID "")" || is_off "$(value_or_default AWS_SECRET_ACCESS_KEY "")"; then
            fail "MAIL_MAILER is $mailer but AWS_ACCESS_KEY_ID or AWS_SECRET_ACCESS_KEY is empty: no mail can be sent. Set it from your sending service."
        fi
        ;;
    *)
        fail "MAIL_MAILER is \"$mailer\", which this check does not support: use smtp with your sending service, or its API mailer (resend, postmark, ses)."
        ;;
esac
mail_from=$(lower "$(value_or_default MAIL_FROM_ADDRESS hello@example.com)")
if [ -z "$mail_from" ] || [ "$mail_from" = "hello@example.com" ]; then
    fail "MAIL_FROM_ADDRESS is empty or the example address: mail would be refused or land in spam. Set the sender address of your domain, e.g. no-reply@iterpipe.com."
fi

# 17
mail_daily_budget=$(value_or_default MAIL_DAILY_BUDGET "")
case $mail_daily_budget in
    ''|*[!0-9]*) mail_daily_budget_ok=0 ;;
    *[1-9]*) mail_daily_budget_ok=1 ;;
    *) mail_daily_budget_ok=0 ;;
esac
if [ "$mail_daily_budget_ok" = 0 ]; then
    fail "MAIL_DAILY_BUDGET is \"$mail_daily_budget\", not a positive whole number: task mail and invitations could use up the sending service's quota and stop password resets. Set it below the service's daily quota, e.g. MAIL_DAILY_BUDGET=80 for 100 mails a day."
fi
check_optional_budget MAIL_HOURLY_BUDGET hourly
check_optional_budget MAIL_MONTHLY_BUDGET monthly

# 17b: the second sender (quote emails and emails to contacts), optional
secondary_mailer=$(value_or_default MAIL_SECONDARY_MAILER "")
if is_off "$secondary_mailer"; then
    warn "MAIL_SECONDARY_MAILER is empty: quote emails and emails to contacts use the main sending service and its budget, the same as password resets. Set up a second sending service (see .env.example)."
else
    case $secondary_mailer in
        "$(value_or_default MAIL_MAILER log)")
            fail "MAIL_SECONDARY_MAILER is \"$secondary_mailer\", the same as MAIL_MAILER: the app then uses one sender and one budget. Use secondary with the MAIL_SECONDARY_ settings, or another API mailer (resend, postmark, ses)."
            ;;
        secondary)
            check_smtp_settings MAIL_SECONDARY
            if [ "$mailer" = "smtp" ] \
                && [ "$(lower "$(value_or_default MAIL_SECONDARY_HOST 127.0.0.1)")" = "$(lower "$(value_or_default MAIL_HOST 127.0.0.1)")" ] \
                && [ "$(value_or_default MAIL_SECONDARY_USERNAME "")" = "$(value_or_default MAIL_USERNAME "")" ]; then
                fail "MAIL_SECONDARY_HOST and MAIL_SECONDARY_USERNAME are the same as the main sender: both budgets would draw on one account. Use a second sending service."
            fi
            ;;
        resend)
            if is_off "$(value_or_default RESEND_API_KEY "")"; then
                fail "MAIL_SECONDARY_MAILER is resend but RESEND_API_KEY is empty: no mail can be sent. Set it from your sending service."
            fi
            ;;
        postmark)
            if is_off "$(value_or_default POSTMARK_API_KEY "")"; then
                fail "MAIL_SECONDARY_MAILER is postmark but POSTMARK_API_KEY is empty: no mail can be sent. Set it from your sending service."
            fi
            ;;
        ses|ses-v2)
            if is_off "$(value_or_default AWS_ACCESS_KEY_ID "")" || is_off "$(value_or_default AWS_SECRET_ACCESS_KEY "")"; then
                fail "MAIL_SECONDARY_MAILER is $secondary_mailer but AWS_ACCESS_KEY_ID or AWS_SECRET_ACCESS_KEY is empty: no mail can be sent. Set it from your sending service."
            fi
            ;;
        *)
            fail "MAIL_SECONDARY_MAILER is \"$secondary_mailer\", which this check does not support: use secondary with the MAIL_SECONDARY_ settings, or an API mailer (resend, postmark, ses)."
            ;;
    esac
    secondary_daily_budget=$(value_or_default MAIL_SECONDARY_DAILY_BUDGET "")
    case $secondary_daily_budget in
        ''|*[!0-9]*) secondary_daily_budget_ok=0 ;;
        *[1-9]*) secondary_daily_budget_ok=1 ;;
        *) secondary_daily_budget_ok=0 ;;
    esac
    if [ "$secondary_daily_budget_ok" = 0 ]; then
        fail "MAIL_SECONDARY_DAILY_BUDGET is \"$secondary_daily_budget\", not a positive whole number: quote emails and emails to contacts could pass the second sending service's quota and be lost. Set it below that service's daily quota, e.g. MAIL_SECONDARY_DAILY_BUDGET=90 for 100 mails a day."
    fi
    check_optional_budget MAIL_SECONDARY_HOURLY_BUDGET hourly
    check_optional_budget MAIL_SECONDARY_MONTHLY_BUDGET monthly
fi

# 17c: the "About us" footer of the main sender's mail (FEAT-244), optional
missing_footer_values=""
for footer_name in MAIL_FOOTER_NAME MAIL_FOOTER_ADDRESS MAIL_FOOTER_PHONE MAIL_FOOTER_EMAIL MAIL_FOOTER_ABUSE_NAME MAIL_FOOTER_ABUSE_CONTACT; do
    footer_value=$(value_or_default "$footer_name" "")
    if is_off "$(trim "$footer_value")"; then
        missing_footer_values="${missing_footer_values:+$missing_footer_values, }$footer_name"
    fi
done
if [ -n "$missing_footer_values" ]; then
    warn "These values of the mail footer are empty: $missing_footer_values. Mail leaves without them, and some sending services require all six (see .env.example)."
fi

# 18
if is_set ANTIVIRUS_ENABLED; then
    antivirus_enabled=$(value_or_default ANTIVIRUS_ENABLED "")
    case $(lower "$antivirus_enabled") in
        true|'(true)') ;;
        *) fail "ANTIVIRUS_ENABLED is \"$antivirus_enabled\": Send email attachments, organization logos and import files would be accepted without a virus scan. Remove the line or set ANTIVIRUS_ENABLED=true, and install ClamAV with setup-antivirus.sh." ;;
    esac
fi
if [ "$(value_or_default ANTIVIRUS_WHEN_UNAVAILABLE refuse)" = "allow" ]; then
    warn "ANTIVIRUS_WHEN_UNAVAILABLE is allow: while ClamAV is down, Send email attachments, organization logos and import files are accepted without a virus scan (logged as contact_mail.attachment_not_scanned and file_upload.not_scanned). Remove the line to refuse them instead."
fi

if [ "$failures" -eq 0 ] && [ "$warnings" -eq 0 ]; then
    echo "Production env check: no problems found."
else
    echo "Production env check: $failures failure(s), $warnings warning(s)."
fi

if [ "$failures" -gt 0 ]; then
    exit 1
fi
exit 0
