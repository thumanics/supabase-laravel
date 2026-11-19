# PostgreSQL 18 + pgvector (as the rest of the platform) + pgBackRest, the tool
# that archives the WAL and takes the base backups a restore to a point in
# time needs. The same image runs the primary, its backup companion and the
# read replica (see docker-compose.yaml).
FROM pgvector/pgvector:pg18

RUN apt-get update \
    && apt-get install -y --no-install-recommends pgbackrest ca-certificates \
    && rm -rf /var/lib/apt/lists/* \
    && mkdir -p /var/lib/pgbackrest /var/log/pgbackrest /var/spool/pgbackrest /etc/pgbackrest/conf.d /etc/postgresql \
    && chown -R postgres:postgres /var/lib/pgbackrest /var/log/pgbackrest /var/spool/pgbackrest /etc/pgbackrest

COPY pg_hba.conf /etc/postgresql/pg_hba.conf
COPY scripts/ /usr/local/bin/
RUN chmod +x /usr/local/bin/network-policy.sh /usr/local/bin/primary-entrypoint.sh /usr/local/bin/backup-loop.sh /usr/local/bin/replica-entrypoint.sh /usr/local/bin/restore-pitr.sh
