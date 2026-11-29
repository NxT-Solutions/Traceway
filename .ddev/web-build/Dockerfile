# Sury builds php8.6-excimer and php8.6-pcov against its newest PHP 8.6 patch
# release, which can be newer than the PHP in DDEV's image. An older PHP then
# cannot load them ("undefined symbol"), so the installed PHP 8.6 packages
# are brought up to the same release first.
RUN apt-get update \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends --only-upgrade \
        $(dpkg-query -W -f='${db:Status-Abbrev} ${Package}\n' 'php8.6-*' | awk '$1 == "ii" { print $2 }') \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends php8.6-pcov php8.6-excimer unzip curl ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && curl -fsSL https://bun.sh/install | BUN_INSTALL=/usr/local bash -s bun-v1.4.5
