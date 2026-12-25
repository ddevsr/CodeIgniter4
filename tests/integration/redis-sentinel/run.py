"""Exercise the published CI4 worker entry point against a live Sentinel quorum."""

from contextlib import ExitStack, suppress
from http.cookiejar import CookieJar
import json
import os
from pathlib import Path
import re
import select
import shutil
import socket
import socketserver
import subprocess
import sys
import tempfile
import threading
import time
from urllib.error import HTTPError
from urllib.request import HTTPCookieProcessor, ProxyHandler, build_opener

FIXTURES = Path(__file__).resolve().parent
REPO = FIXTURES.parents[2]
DATA_ADMIN = ("data-ops", "data-ops-pass")
SENTINEL_ADMIN = ("sentinel-ops", "sentinel-ops-pass")


def wait_for(description, condition, timeout=30):
    deadline = time.monotonic() + timeout
    while time.monotonic() < deadline:
        try:
            if condition():
                return
        except (OSError, subprocess.TimeoutExpired):
            pass
        time.sleep(0.25)
    raise RuntimeError(f"Timed out waiting for {description}")


def loopback_ports(count):
    with ExitStack() as stack:
        sockets = [stack.enter_context(socket.socket()) for _ in range(count)]
        for sock in sockets:
            sock.setsockopt(socket.SOL_SOCKET, socket.SO_EXCLUSIVEADDRUSE, 1)
            sock.bind(("127.0.0.1", 0))
        return [sock.getsockname()[1] for sock in sockets]


class RedisRelay(socketserver.ThreadingTCPServer):
    """Drop the reply to a single named increment after Redis has executed it."""

    daemon_threads = True

    def __init__(self, target_port):
        super().__init__(("127.0.0.1", 0), RedisRelayHandler)
        self.target_port = target_port
        self.dropped_replies = []


class RedisRelayHandler(socketserver.BaseRequestHandler):
    def handle(self):
        marker = b"\r\ninterrupted-counter\r\n"
        recent_request = b""
        interrupted = False
        reply = b""
        with (
            suppress(ConnectionResetError, BrokenPipeError),
            socket.create_connection(("127.0.0.1", self.server.target_port), timeout=3) as redis,
        ):
            redis.settimeout(None)
            while True:
                readable, _, _ = select.select([self.request, redis], [], [])
                for source in readable:
                    data = source.recv(65536)
                    if not data:
                        return
                    if source is self.request:
                        request = recent_request + data
                        interrupted |= marker in request
                        recent_request = request[-len(marker):]
                        redis.sendall(data)
                    elif interrupted:
                        reply += data
                        if b"\r\n" in reply:
                            self.server.dropped_replies.append(reply)
                            return
                    else:
                        self.request.sendall(data)


def replace_config(path, pattern, replacement):
    # Fail explicitly if the application template changes.
    content, count = re.subn(pattern, lambda _: replacement, path.read_text(encoding="utf-8"))
    if count != 1:
        raise RuntimeError(f"Expected one match for {pattern!r} in {path.name}, got {count}")
    path.write_text(content, encoding="utf-8")


def make_app(directory, driver, sentinels, http_port, franken_dir):
    app = directory / "app"
    config = app / "Config"
    shutil.copytree(REPO / "app", app)
    shutil.copyfile(FIXTURES / "Probe.php.tpl", app / "Controllers/Probe.php")
    with (config / "Routes.php").open("a", encoding="utf-8") as routes:
        routes.write("\n$routes->get('probe/(:segment)', 'Probe::run/$1');\n")

    replace_config(config / "Filters.php", r"'forcehttps',", "")
    replace_config(config / "Paths.php", r"__DIR__ \. '/../../system'",
                   repr((REPO / "system").as_posix()))
    replace_config(config / "Constants.php", r"ROOTPATH \. 'vendor/autoload.php'",
                   repr((REPO / "vendor/autoload.php").as_posix()))

    hosts = ", ".join(f"'127.0.0.1:{port}'" for port in sentinels)
    redis = f"""public array $redis = [
        'username' => 'redis-app', 'password' => 'redis-app-pass',
        'database' => 4, 'timeout' => 0.8, 'persistent' => true,
        'sentinel' => [
            'service' => 'ci4', 'hosts' => [{hosts}],
            'username' => 'sentinel-app', 'password' => 'sentinel-app-pass', 'timeout' => 0.5,
        ],
    ];"""
    replace_config(config / "Cache.php", r"public array \$redis = \[[\s\S]*?\];", redis)
    replace_config(config / "Session.php", r"public array \$redis = \[[\s\S]*?\];",
                   redis.replace("'database' => 4", "'prefix' => 'probe-session:', 'database' => 4"))

    replace_config(config / "Cache.php", r"public string \$handler = 'file';",
                   f"public string $handler = '{driver}';")
    replace_config(config / "Session.php", r"public string \$driver = FileHandler::class;",
                   r"public string $driver = \CodeIgniter\Session\Handlers\RedisHandler::class;")

    for folder in ("public", "writable/cache", "writable/logs", "writable/session",
                   "writable/uploads", "writable/debugbar"):
        (directory / folder).mkdir(parents=True)
    worker = directory / "public/frankenphp-worker.php"
    shutil.copyfile(REPO / "system/Commands/Worker/Views/frankenphp-worker.php.tpl", worker)
    (directory / "php.ini").write_text(
        f'extension_dir="{(franken_dir / "ext").as_posix()}"\n'
        "extension=intl\nextension=mbstring\nextension=redis\n", encoding="utf-8")
    (directory / "Caddyfile").write_text(f"""\
{{
    admin off
    auto_https off
    frankenphp {{
        worker "{worker.as_posix()}" 1
    }}
}}
http://127.0.0.1:{http_port} {{
    root * "{worker.parent.as_posix()}"
    php_server {{
        index frankenphp-worker.php
        try_files {{path}} /frankenphp-worker.php
    }}
}}
""", encoding="utf-8")


def run(driver, runtime, directory):
    franken = runtime / "franken/frankenphp.exe"
    server = next((runtime / "redis").rglob("redis-server.exe"))
    cli = server.with_name("redis-cli.exe")
    primary_port, replica_port, *remaining = loopback_ports(6)
    sentinel_ports = remaining[:3]
    http_port = remaining[3]
    relay = RedisRelay(replica_port)
    announced_port = relay.server_address[1]
    make_app(directory, driver, sentinel_ports, http_port, franken.parent)

    processes = []
    http = build_opener(ProxyHandler({}), HTTPCookieProcessor(CookieJar()))

    def start(binary, args, name, env=None):
        with (directory / f"{name}.log").open("wb") as log:
            process = subprocess.Popen(
                [binary, *args], cwd=directory, env=env, stdout=log,
                stderr=subprocess.STDOUT, creationflags=subprocess.CREATE_NO_WINDOW,
            )
        processes.append(process)
        return process

    def redis(port, credentials, *args):
        result = subprocess.run(
            [cli, "-h", "127.0.0.1", "-p", str(port), "--user", credentials[0], "--raw", *args],
            env=dict(os.environ, REDISCLI_AUTH=credentials[1]), text=True,
            capture_output=True, timeout=3, creationflags=subprocess.CREATE_NO_WINDOW,
        )
        return result.stdout.strip()

    def node(port, contents, sentinel=False):
        name = f"redis-{port}"
        config = f"{name}.conf"
        (directory / config).write_text(f"bind 127.0.0.1\nport {port}\n{contents}", encoding="utf-8")
        return start(server, [config, "--sentinel"] if sentinel else [config], name)

    def call(phase):
        try:
            with http.open(f"http://127.0.0.1:{http_port}/probe/{phase}", timeout=10) as response:
                result = json.load(response)
        except HTTPError as error:
            raise RuntimeError(f"{phase} returned HTTP {error.code}: {error.read(2000)!r}") from error
        if phase != "interrupt":
            assert result["mode"] is True and result["sapi"] == "frankenphp", result
            assert result["sameCache"] is True and result["saved"] is True, result
        return result

    def worker_ready():
        with socket.create_connection(("127.0.0.1", http_port), 0.5):
            return True

    def sentinel_sees_ready_replica(port):
        # This topology has one replica. The raw reply lists alternating field names and values.
        fields = redis(port, SENTINEL_ADMIN, "SENTINEL", "replicas", "ci4").splitlines()
        replica = dict(zip(fields[::2], fields[1::2]))
        return (
            replica.get("port") == str(announced_port)
            and replica.get("flags") == "slave"
            and replica.get("master-link-status") == "ok"
        )

    data_config = """\
save ""
user default off
user data-ops on >data-ops-pass ~* &* +@all
user redis-app on >redis-app-pass ~* +@all
masteruser data-ops
masterauth data-ops-pass
"""
    sentinel_config = f"""\
user default off
user sentinel-ops on >sentinel-ops-pass ~* &* +@all
user sentinel-app on >sentinel-app-pass -@all +sentinel|get-master-addr-by-name
sentinel sentinel-user sentinel-ops
sentinel sentinel-pass sentinel-ops-pass
sentinel monitor ci4 127.0.0.1 {primary_port} 2
sentinel auth-user ci4 data-ops
sentinel auth-pass ci4 data-ops-pass
sentinel down-after-milliseconds ci4 1500
sentinel failover-timeout ci4 12000
"""
    relay_thread = threading.Thread(target=relay.serve_forever, daemon=True)
    relay_thread.start()
    try:
        primary = node(primary_port, data_config + "dbfilename primary.rdb\n")
        node(replica_port, data_config + f"dbfilename replica.rdb\nreplicaof 127.0.0.1 {primary_port}\n"
             f"replica-announce-ip 127.0.0.1\nreplica-announce-port {announced_port}\n")
        sentinels = [node(port, sentinel_config, sentinel=True) for port in sentinel_ports]

        wait_for("replication", lambda: "master_link_status:up" in redis(replica_port, DATA_ADMIN, "INFO", "replication"))
        wait_for("three-Sentinel quorum", lambda: all(
            redis(port, SENTINEL_ADMIN, "SENTINEL", "CKQUORUM", "ci4").startswith("OK 3")
            for port in sentinel_ports
        ))
        start(franken, ["run", "--config", "Caddyfile", "--adapter", "caddyfile"], "worker",
              dict(os.environ, PHPRC=str(directory), CI_ENVIRONMENT="production",
                   XDG_DATA_HOME=str(directory / "caddy-data"), XDG_CONFIG_HOME=str(directory / "caddy-config")))
        wait_for("FrankenPHP listener", worker_ready, timeout=12)
        seeded = call("seed")
        handler = "RedisHandler" if driver == "redis" else "PredisHandler"
        assert seeded["handler"] == f"CodeIgniter\\Cache\\Handlers\\{handler}", seeded
        assert seeded["cache"] is None and seeded["session"] is None and seeded["sessionId"], seeded
        assert seeded["rejected"] == dict.fromkeys(
            ("sentinel_cache", "redis_cache", "sentinel_session", "redis_session"), True
        ), seeded

        # The worker template closes the session after the response. Wait for
        # both writes and the release of the session lock to reach the replica.
        session_key = "probe-session:" + seeded["sessionId"]
        wait_for("replicated cache entry and closed session", lambda: (
            redis(replica_port, DATA_ADMIN, "-n", "4", "HGET", "probe", "__ci_value") == "seed"
            and 'probe|s:4:"seed";' in redis(replica_port, DATA_ADMIN, "-n", "4", "GET", session_key)
            and redis(replica_port, DATA_ADMIN, "-n", "4", "EXISTS", session_key + ":lock") == "0"
        ))
        wait_for("all Sentinels to discover the healthy replica", lambda: all(
            sentinel_sees_ready_replica(port) for port in sentinel_ports
        ))
        primary.kill()
        primary.wait(timeout=5)
        wait_for("automatic promotion", lambda: all(
            redis(port, SENTINEL_ADMIN, "SENTINEL", "get-master-addr-by-name", "ci4").splitlines()
            == ["127.0.0.1", str(announced_port)] for port in sentinel_ports
        ))
        for phase, previous in (("recovered", "seed"), ("verified", "recovered")):
            result = call(phase)
            assert result["worker"] == seeded["worker"] and result["sessionId"] == seeded["sessionId"], result
            assert result["cache"] == previous and result["session"] == previous, result

        interrupted = call("interrupt")
        assert interrupted == {"worker": seeded["worker"], "interrupted": True}, interrupted
        assert relay.dropped_replies == [b":1\r\n"], relay.dropped_replies
        after_interrupt = call("after-interrupt")
        assert after_interrupt["worker"] == seeded["worker"] and after_interrupt["sessionId"] == seeded["sessionId"], after_interrupt
        assert after_interrupt["cache"] == "verified" and after_interrupt["session"] == "verified", after_interrupt
        assert redis(replica_port, DATA_ADMIN, "-n", "4", "HGET", "interrupted-counter", "__ci_value") == "1"

        for sentinel in sentinels:
            sentinel.kill()
            sentinel.wait(timeout=5)
        outage = call("sentinel-outage")
        assert outage["worker"] == seeded["worker"] and outage["sessionId"] == seeded["sessionId"], outage
        assert outage["cache"] == "after-interrupt" and outage["session"] == "after-interrupt", outage

        print(f"{driver}: ACL, failover, interrupted increment, and Sentinel-only outage passed", flush=True)
    finally:
        for process in reversed(processes):
            if process.poll() is None:
                process.kill()
                process.wait(timeout=5)
        relay.shutdown()
        relay.server_close()


if __name__ == "__main__":
    with tempfile.TemporaryDirectory(prefix="worker-", dir=sys.argv[2]) as fixture:
        directory = Path(fixture)
        try:
            run(sys.argv[1], Path(sys.argv[2]), directory)
        except Exception:
            for log in sorted(directory.rglob("*.log")):
                print(f"\n{log.relative_to(directory)}", file=sys.stderr)
                print("\n".join(log.read_text(encoding="utf-8", errors="replace").splitlines()[-25:]), file=sys.stderr)
            raise
