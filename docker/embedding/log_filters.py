import contextvars
import logging

request_id_var = contextvars.ContextVar("request_id", default="-")

class RequestIdFilter(logging.Filter):
    def filter(self, record):
        record.request_id = request_id_var.get()
        return True

class HealthOkFilter(logging.Filter):
    """Drop uvicorn access lines for successful /health calls."""

    def filter(self, record: logging.LogRecord) -> bool:
        args = record.args
        # uvicorn access args: (client_addr, method, path, http_version, status_code)
        if isinstance(args, tuple) and len(args) >= 5:
            path, status = str(args[2]), args[4]
            if path.split("?")[0] == "/health" and int(status) < 400:
                return False
        return True