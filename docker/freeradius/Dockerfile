# FreeRADIUS 3.2 reading PHPNuxBill's RADIUS tables (MySQL mode), asking radius.php only to activate a new voucher.
FROM freeradius/freeradius-server:3.2.11

RUN apt-get update \
    && apt-get install -y --no-install-recommends mariadb-client \
    && rm -rf /var/lib/apt/lists/*

# EAP (and the inner-tunnel site it needs, which also listens on 127.0.0.1:18120) is not used by hotspot or PPPoE logins
RUN rm -f /etc/freeradius/sites-enabled/inner-tunnel /etc/freeradius/mods-enabled/eap

COPY sql /etc/freeradius/mods-enabled/sql
COPY rest /etc/freeradius/mods-enabled/rest
COPY default /etc/freeradius/sites-enabled/default
COPY clients.conf /etc/freeradius/clients.conf
COPY counters /etc/freeradius/mods-enabled/counters
COPY dictionary.phpnuxbill /etc/freeradius/dictionary.phpnuxbill
RUN echo '$INCLUDE dictionary.phpnuxbill' >> /etc/freeradius/dictionary

# (The rewrite depends on the expressions the queries.conf of FreeRADIUS 3.2.11 uses: check the queries whenever the image tag
# changes. The grep below stops the build if any NAS-IP-Address expression is left.)
# The router of a session is stored as the address its packets come from (its VPN tunnel address), not the NAS-IP-Address
# it writes in them: that one can be a LAN address shared by many routers. PHPNuxBill finds the router to send a
# disconnect to by this address, in its NAS list. (IPv4 only, as RADIUS_LISTEN is: run.sh)
RUN q=/etc/freeradius/mods-config/sql/main/mysql/queries.conf \
    && sed -i -e "s/%{%{NAS-IPv6-Address}:-%{NAS-IP-Address}}/%{Packet-Src-IP-Address}/g" \
              -e "s/%{NAS-IP-Address}/%{Packet-Src-IP-Address}/g" "$q" \
    && ! grep -q "NAS-IP-Address}" "$q"
# Names are escaped the way MySQL does (auto_escape), not by FreeRADIUS's own =XX codes: PHPNuxBill writes them as they are, so
# a name with a character outside safe_characters (a + in a phone number, a quote) is then found. The sign-in log (radpostauth)
# keeps no password: the stock query writes the one each attempt sent, a mistyped one too. And a Stop for a session with no
# record is not inserted (the stop section's second query, the insert, is switched off with "-"): a renewal disconnects the
# account and clears its records before it saves the recharge's new start, so the ended session's Stop, which arrives just
# then, cannot yet be told from a new session's, and would put the last plan's time and data back against the new one. (A
# session whose Start and every Interim-Update were lost is therefore not recorded; the default site leaves out an old
# session's Interim-Update.) The checks stop the build if a change did not take.
RUN q=/etc/freeradius/mods-config/sql/main/mysql/queries.conf \
    && sed -i "s/^#auto_escape = yes/auto_escape = yes/" "$q" && grep -q "^auto_escape = yes" "$q" \
    && sed -i "s/'%{%{User-Password}:-%{Chap-Password}}'/''/" "$q" && ! grep -q "User-Password}:-%{Chap-Password}" "$q" \
    && awk '/^\t\tstop [{]/ { stop = 1; n = 0 } stop && /^\t\t\tquery = / { n++; if (n == 2) sub(/query = /, "-query = ") } stop && /^\t\t[}]/ { stop = 0 } { print }' "$q" > "$q.new" \
    && mv "$q.new" "$q" \
    && awk '/^\t\tstop [{]/ { stop = 1 } stop && /^\t\t\tquery = / { n++ } stop && /^\t\t\t-query = / && !m { m = 1; first = 1 } first && /INSERT INTO/ { ins = 1 } first && /^\t\t\t-?query = / && !/^\t\t\t-query = / { first = 0 } stop && /^\t\t[}]/ { stop = 0; first = 0 } END { exit !(n == 1 && ins) }' "$q"

COPY run.sh /run.sh
RUN chmod +x /run.sh
ENTRYPOINT ["/run.sh"]
