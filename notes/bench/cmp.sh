# usage (copy with fpm-threads): THREADS=<t> cmp-fa-threads.sh fpm-threads <children> <fibers> ; cmp-fa.sh <classic|worker|async|franken|franken-async|reacthook|react> <n> [concurrency] [path]
# franken-async: <n> worker threads x <concurrency> requests each (FrankenPHP async worker, kernel per request in flight)
mode=$1; n=$2; conc=${3:-1}; path=${4:-bench}
[ $mode = react ] && path=bench-react
pkill -9 -f '[p]hp-fpm'; pkill nginx; pkill -x frankenphp; pkill -f '[f]rankenphp-async run'; pkill -f '[s]erver.*.php'; sleep 6
export APP_ENV=prod APP_DEBUG=0 APP_SECRET=x DEFAULT_URI=http://localhost
cd /tmp/sf/app
ini="opcache.enable=1
opcache.validate_timestamps=0
opcache.memory_consumption=256
opcache.max_accelerated_files=20000
realpath_cache_size=4M
realpath_cache_ttl=600"
case $mode in
classic|worker|async|fpm-threads)
  cat > /tmp/fpm.conf <<C
[global]
error_log = /tmp/fpm.log
[www]
user = nobody
group = nogroup
listen = 127.0.0.1:9000
listen.backlog = 4096
pm = static
pm.max_children = $n
chdir = /tmp/sf/app
clear_env = no
env[APP_ENV] = prod
env[APP_DEBUG] = 0
env[APP_SECRET] = x
env[DEFAULT_URI] = http://localhost
env[DATABASE_URL] = "postgresql://postgres@fpma-pg:5432/postgres?serverVersion=16&charset=utf8"
env[BENCH_PERSIST] = ${PERSIST:-0}
php_admin_value[max_execution_time] = ${MAXEXEC:-30}
C
  [ $mode != classic ] && cat >> /tmp/fpm.conf <<C
worker.script = ${WORKER:-/tmp/sf/app/worker.php}
worker.concurrency = $conc
C
  [ $mode = fpm-threads ] && echo "worker.threads = ${THREADS:-1}" >> /tmp/fpm.conf
  FPMBIN=${FPMBIN:?set FPMBIN}
  cat > /tmp/nginx-sf.conf <<'N'
worker_processes 4;
pid /tmp/nginx.pid;
error_log /tmp/nginx.log;
events { worker_connections 4096; }
http {
  access_log off;
  upstream fpm { server 127.0.0.1:9000; keepalive 256; }
  server {
    listen 8000 backlog=4096;
    location / {
      include /etc/nginx/fastcgi_params;
      fastcgi_param SCRIPT_FILENAME /tmp/sf/app/public/index.php;
      fastcgi_param SCRIPT_NAME /index.php;
      fastcgi_read_timeout 120;
      FASTCGI_KEEP
      fastcgi_pass fpm;
    }
  }
}
N
  if [ "$KEEPALIVE" = 1 ]; then sed -i 's|FASTCGI_KEEP|fastcgi_keep_conn on;|' /tmp/nginx-sf.conf; else sed -i 's|FASTCGI_KEEP||' /tmp/nginx-sf.conf; fi
  rm -f /tmp/fpm.log
  $FPMBIN -n -y /tmp/fpm.conf -d opcache.enable=1 -d opcache.validate_timestamps=0 -d opcache.memory_consumption=256 -D || exit 1
  nginx -c /tmp/nginx-sf.conf; sleep 2;;
franken)
  mkdir -p /tmp/franken-ini && echo "$ini" > /tmp/franken-ini/php.ini
  cp /scratch/react/frank-worker.php /tmp/sf/app/public/frank-worker.php
  cat > /tmp/Caddyfile <<C
{
	admin off
	auto_https off
	frankenphp {
		num_threads 1
		max_threads $((n + 1))
		worker /tmp/sf/app/public/frank-worker.php $n
	}
}
:8000 {
	root * /tmp/sf/app/public
	php_server {
		try_files {path} frank-worker.php
	}
}
C
  DATABASE_URL="postgresql://postgres@fpma-pg:5432/postgres?serverVersion=16&charset=utf8" PHPRC=/tmp/franken-ini nohup frankenphp run --config /tmp/Caddyfile --adapter caddyfile >/tmp/franken.log 2>&1 &
  sleep 3;;
franken-classic)
  mkdir -p /tmp/franken-ini && echo "$ini" > /tmp/franken-ini/php.ini
  cat > /tmp/Caddyfile <<C
{
	admin off
	auto_https off
	frankenphp {
		num_threads $n
	}
}
:8000 {
	root * /tmp/sf/app/public
	php_server
}
C
  DATABASE_URL="postgresql://postgres@fpma-pg:5432/postgres?serverVersion=16&charset=utf8" PHPRC=/tmp/franken-ini nohup frankenphp run --config /tmp/Caddyfile --adapter caddyfile >/tmp/franken.log 2>&1 &
  sleep 3;;
franken-async)
  mkdir -p /tmp/franken-ini && echo "$ini" > /tmp/franken-ini/php.ini
  cp /scratch/react/frank-async-worker.php /tmp/sf/app/public/frank-async-worker.php
  cat > /tmp/Caddyfile.async <<C
{
	admin off
	auto_https off
	frankenphp {
		num_threads $((n + 1))
		worker /tmp/sf/app/public/frank-async-worker.php {
			num $n
			concurrency $conc
		}
	}
}
:8000 {
	root * /tmp/sf/app/public
	php_server {
		try_files {path} frank-async-worker.php
	}
}
C
  PHPRC=/tmp/franken-ini nohup frankenphp-async run --config /tmp/Caddyfile.async --adapter caddyfile >/tmp/franken-async.log 2>&1 &
  sleep 3;;
reacthook)
  for i in $(seq 1 $n); do
    nohup /build/release/sapi/cli/php -n -d extension=/scratch/reactio/reactio.so -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d memory_limit=1G /scratch/react/server-hook.php 8000 >/tmp/react$i.log 2>&1 &
  done
  sleep 3;;
react)
  for i in $(seq 1 $n); do
    nohup /build/release/sapi/cli/php -n -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d memory_limit=1G /scratch/react/server.php 8000 >/tmp/react$i.log 2>&1 &
  done
  sleep 3;;
esac
body=$(curl -s -m 10 http://127.0.0.1:8000/$path | head -c 60)
echo "[$mode n=$n] probe: $body"
if [ -n "$AFTER" ]; then
  sh -c "$AFTER"
  pkill -x frankenphp; pkill -f '[f]rankenphp-async run'; pkill -f '[s]erver.*.php'; pkill -9 -f '[p]hp-fpm'; pkill nginx
  exit 0
fi
wrk -t4 -c128 -d4s --timeout 10s http://127.0.0.1:8000/$path >/dev/null
cpu() { for d in /proc/[0-9]*; do awk -v d=$d '{c=$2; gsub(/[()]/,"",c); if (c=="php-fpm"||c=="php"||c=="nginx"||c ~ /^frankenphp/) {u[c]+=$14; s[c]+=$15}} END{for (k in u) print k, u[k], s[k]}' $d/stat 2>/dev/null; done | awk '{u[$1]+=$2; s[$1]+=$3} END{for (k in u) print k, u[k], s[k]}' | sort; }
cpu > /tmp/cpu0.txt
out=$(wrk -t4 -c128 -d12s --timeout 10s --latency http://127.0.0.1:8000/$path)
cpu > /tmp/cpu1.txt
total=$(echo "$out" | awk '/requests in/{print $1}')
paste /tmp/cpu0.txt /tmp/cpu1.txt | awk -v t=$total '{printf "CPU %s: user %.3f ms sys %.3f ms per request\n", $1, ($5-$2)*10/t, ($6-$3)*10/t}'
rps=$(echo "$out" | awk '/Requests\/sec/{print $2}')
p50=$(echo "$out" | awk '$1=="50%"{print $2}')
p99=$(echo "$out" | awk '$1=="99%"{print $2}')
bad=$(echo "$out" | awk '/Non-2xx|Socket errors/' | tr '\n' ' ')
rss=$(ps -eo rss=,comm= | awk '$2=="php-fpm"||$2=="php"||$2 ~ /^frankenphp/' | awk '{s+=$1} END{printf "%d", s/1024}')
pss=0
for d in /proc/[0-9]*; do
  c=$(cat $d/comm 2>/dev/null); case "$c" in php-fpm|php|frankenphp*) v=$(awk '/^Pss:/{print $2}' $d/smaps_rollup 2>/dev/null); pss=$((pss + ${v:-0}));; esac
done
pss=$((pss/1024))
est=$(for d in /proc/[0-9]*; do c=$(cat $d/comm 2>/dev/null); case "$c" in php-fpm|php|frankenphp*) cat $d/statm 2>/dev/null;; esac; done | awk '{priv+=$2-$3; if($3>sh)sh=$3} END{printf "%d", (priv+sh)*4/1024}')
nthr=0; nproc_=0; for d in /proc/[0-9]*; do c=$(cat $d/comm 2>/dev/null); st=$(awk '/^State:/{print $2}' $d/status 2>/dev/null); [ "$st" = Z ] && continue; case "$c" in php-fpm|frankenphp*) nproc_=$((nproc_ + 1)); nthr=$((nthr + $(ls $d/task 2>/dev/null | wc -l)));; esac; done
crash=$(grep -ciE 'signal|SEGV|ABRT|exited on|ERROR' /tmp/fpm.log 2>/dev/null)
echo "EXTRA procs=$nproc_ threads=$nthr fpmlog_errors=${crash:-0}"
echo "RESULT $mode $n x${THREADS:-1}t x$conc $rps $p50 $p99 ${rss}MB rss ${est}MB private+shared-once $bad"
pkill -x frankenphp; pkill -f '[f]rankenphp-async run'; pkill -f '[s]erver.*.php'; pkill -9 -f '[p]hp-fpm'; pkill nginx
