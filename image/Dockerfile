FROM wheelybird/luminary@sha256:a9f6906e6d30eefce121d9188a431f7dbb118527196ea65f7c0da8905a974a41
COPY patch-glia.php /tmp/patch-glia.php
COPY patch-mixed-groups.php /tmp/patch-mixed-groups.php
RUN php /tmp/patch-glia.php \
 && php /tmp/patch-mixed-groups.php \
 && chown www-data:www-data /opt/luminary/includes/ldap_functions.inc.php /opt/luminary/includes/config_registry.inc.php \
 && rm -f /tmp/patch-glia.php /tmp/patch-mixed-groups.php
