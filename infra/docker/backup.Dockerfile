# Encrypted backups of the database and the stored files. Same PostgreSQL version as the server.
FROM postgres:19
RUN apt-get update && apt-get install -y --no-install-recommends age && rm -rf /var/lib/apt/lists/*
COPY infra/deploy/backup.sh infra/deploy/restore.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/backup.sh /usr/local/bin/restore.sh
ENTRYPOINT ["backup.sh"]
CMD ["daily"]
