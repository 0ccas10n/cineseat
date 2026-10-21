#!/bin/sh
# B3 — login thật: GET form lấy cookie + CSRF, rồi POST lại kèm cookie jar.
set -e
cd /tmp
rm -f jar.txt

TOKEN=$(curl -s -c jar.txt http://127.0.0.1:8099/login \
  | grep -o 'name="_csrf_token" value="[a-f0-9]*"' \
  | sed 's/.*value="//; s/"$//')

echo "csrf_token=$TOKEN"

curl -s -i -b jar.txt -c jar.txt -X POST \
  -d "email=smoke@w5c.test" \
  -d "password=SmokePass1!" \
  -d "_csrf_token=$TOKEN" \
  http://127.0.0.1:8099/login | head -10