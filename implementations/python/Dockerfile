FROM python:3.13-slim
WORKDIR /app/implementations/python
COPY implementations/python/pyproject.toml implementations/python/README.md implementations/python/requirements.txt ./
COPY implementations/python/src ./src
COPY implementations/python/tests ./tests
COPY TEST_VECTORS.json FEDERATION_SCENARIOS.json /app/
RUN python -m pip install --no-cache-dir -r requirements.txt \
    && python -m pip install --no-cache-dir --no-deps . \
    && python -m unittest discover -s tests -t . \
    && useradd --uid 10001 --create-home oncf \
    && mkdir -p /var/lib/oncf \
    && chown oncf:oncf /var/lib/oncf
ENV ONCF_DATABASE=/var/lib/oncf/oncf.sqlite
USER 10001:10001
VOLUME ["/var/lib/oncf"]
EXPOSE 8080
ENTRYPOINT ["python", "-m", "oncf"]
CMD ["serve", "--host", "0.0.0.0", "--port", "8080"]
