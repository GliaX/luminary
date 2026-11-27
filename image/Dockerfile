FROM wheelybird/luminary@sha256:a9f6906e6d30eefce121d9188a431f7dbb118527196ea65f7c0da8905a974a41
COPY patch-account-id.php /tmp/patch-account-id.php
RUN php /tmp/patch-account-id.php \
 && chown www-data:www-data /opt/luminary/includes/ldap_functions.inc.php \
 && rm -f /tmp/patch-account-id.php
