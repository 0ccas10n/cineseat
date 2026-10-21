#!/bin/sh
# B5 — /health và / giữ hợp đồng cũ: KHÔNG tạo session, KHÔNG set cookie.
set -e
cd /tmp

before=$(mysql -N -uroot -p"$MYSQL_ROOT_PASSWORD" cinema_booking_test \
  -e 'SELECT COUNT(*) FROM user_sessions' 2>/dev/null)

echo "sessions before = $before"

echo "--- GET /health ---"
curl -s -i http://127.0.0.1:8099/health | grep -iE 'HTTP/|set-cookie' || echo "(no Set-Cookie)"
curl -s -o /dev/null -w "health status=%{http_code}\n" http://127.0.0.1:8099/health

echo "--- GET / ---"
curl -s -i http://127.0.0.1:8099/ | grep -iE 'HTTP/|set-cookie' || echo "(no Set-Cookie)"
curl -s -o /dev/null -w "home status=%{http_code}\n" http://127.0.0.1:8099/

after=$(mysql -N -uroot -p"$MYSQL_ROOT_PASSWORD" cinema_booking_test \
  -e 'SELECT COUNT(*) FROM user_sessions' 2>/dev/null)

echo "sessions after  = $after"
if [ "$before" = "$after" ]; then
  echo "PASS: / và /health KHÔNG tạo session"
else
  echo "FAIL: session count thay đổi"
fi