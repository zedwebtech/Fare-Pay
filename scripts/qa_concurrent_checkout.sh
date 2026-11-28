#!/bin/bash
# QA: N concurrent card checkouts on the QA company (mock gateway) + mail cron in parallel.
# usage: scripts/qa_concurrent_checkout.sh [N]
BASE=${BASE:-http://127.0.0.1:3000}
N=${1:-6}
TOKEN=$(cd /app && php -r 'require "/app/bootstrap.php"; echo mail_cron_token();')
one() {
  i=$1; jar=$(mktemp); card="4111111111111111"; [ "$i" = "3" ] && card="4000000000000002"
  page=$(curl -s -c "$jar" -b "$jar" "$BASE/qa-automation-test-co/qatest01")
  csrf=$(echo "$page" | grep -o 'name="_csrf" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  nonce=$(echo "$page" | grep -o 'name="pay_nonce" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  t0=$(date +%s.%N)
  code=$(curl -s -o /tmp/qa_cc_$i.html -w "%{http_code} %{redirect_url}" -c "$jar" -b "$jar" -X POST "$BASE/qa-automation-test-co/qatest01/charge" \
    --data-urlencode "_csrf=$csrf" --data-urlencode "pay_nonce=$nonce" --data-urlencode "amount=4$i.50" \
    --data-urlencode "email=qa.concurrent$i@example.com" --data-urlencode "first_name=Concurrent" --data-urlencode "last_name=Buyer$i" \
    --data-urlencode "phone=+1 555 010$i" --data-urlencode "address1=$i Main St" --data-urlencode "city=Austin" --data-urlencode "state=TX" \
    --data-urlencode "zip=78701" --data-urlencode "country=United States" --data-urlencode "age=35" \
    --data-urlencode "card_number=$card" --data-urlencode "card_exp=12/28" --data-urlencode "card_cvv=123")
  t1=$(date +%s.%N)
  echo "buyer $i: $code ($(python3 -c "print(round($t1-$t0,2))")s)"
  rm -f "$jar"
}
for i in $(seq 1 $N); do one $i & done
curl -s "$BASE/cron?token=$TOKEN&job=mail" > /tmp/qa_cron1.json &
sleep 0.4; curl -s "$BASE/cron?token=$TOKEN&job=mail" > /tmp/qa_cron2.json &
wait
echo "cron: $(cat /tmp/qa_cron1.json) | $(cat /tmp/qa_cron2.json)"
