#!/bin/sh
# B4 — 429 + Retry-After qua HTTP thật, DÙNG CSRF TOKEN HỢP LỆ.
# Không có token → 403, đó KHÔNG phải rate limiting.
set -e
cd /tmp

# Mỗi lần lấy session + token MỚI qua GET, rồi POST sai password hợp lệ về CSRF.
i=1
while [ $i -le 6 ]; do
  rm -f jar.txt
  TOKEN=$(curl -s -c jar.txt http://127.0.0.1:8099/login \
    | grep -o 'name="_csrf_token" value="[a-f0-9]*"' \
    | sed 's/.*value="//; s/"$//')

  CODE=$(curl -s -o /dev/null -w "%{http_code}" -b jar.txt -c jar.txt -X POST \
    -d "email=rl-smoke@w5c.test" \
    -d "password=WrongPass1!" \
    -d "_csrf_token=$TOKEN" \
    http://127.0.0.1:8099/login)

  echo "attempt $i -> $CODE"

  if [ "$CODE" = "429" ]; then
    echo "--- headers của lần bị chặn ---"
    curl -s -D - -o /dev/null -b jar.txt -c jar.txt -X POST \
      -d "email=rl-smoke@w5c.test" \
      -d "password=WrongPass1!" \
      -d "_csrf_token=$TOKEN" \
      http://127.0.0.1:8099/login | grep -iE 'HTTP/|retry-after'
    break
  fi
  i=$((i + 1))
done