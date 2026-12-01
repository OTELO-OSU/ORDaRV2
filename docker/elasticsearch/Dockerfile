FROM docker.elastic.co/elasticsearch/elasticsearch:9.5.5

USER root

# Keep the JVM's native GC log rotation, but limit retention to 7 files.
# The JVM rotates by size only, so adjust filesize to match your daily GC volume.
RUN sed -i 's|:filecount=32,filesize=64m|:filecount=7,filesize=64m|' /usr/share/elasticsearch/config/jvm.options \
 && grep -q 'file=.*gc.log:.*filecount=7' /usr/share/elasticsearch/config/jvm.options

COPY --from=tianon/gosu:latest /gosu /usr/local/bin/gosu

COPY ./docker/elasticsearch/entrypoint.sh /usr/local/bin/es-entrypoint.sh
RUN chmod +x /usr/local/bin/es-entrypoint.sh

ENTRYPOINT ["/usr/local/bin/es-entrypoint.sh"]
CMD ["eswrapper"]