FROM postgres:18.6-alpine@sha256:4ef4dbc939d61acea57712655ddb4b4ab27419c913f94cca0cd57cb3ea3c2280

COPY docker/database/pg-entrypoint.sh /usr/local/bin/pg-entrypoint.sh
RUN chmod +x /usr/local/bin/pg-entrypoint.sh

ENTRYPOINT ["/usr/local/bin/pg-entrypoint.sh"]
CMD ["postgres", \
     "-c", "logging_collector=on", \
     "-c", "log_directory=/var/log/postgresql", \
     "-c", "log_filename=postgresql.log", \
     "-c", "log_rotation_age=0", \
     "-c", "log_rotation_size=0", \
     "-c", "log_min_messages=warning", \
     "-c", "log_min_error_statement=error", \
     "-c", "log_min_duration_statement=2000", \
     "-c", "log_line_prefix=%m [%p] %u@%d "]