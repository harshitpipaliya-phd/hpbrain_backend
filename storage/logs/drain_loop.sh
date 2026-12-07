cd /c/hpbrain_backend
while true; do
  php artisan tinker --execute="DB::table('hpbrain_kg_graph_outbox')->where('status','SENDING')->update(['status'=>'PENDING']);" >/dev/null 2>&1
  remaining=$(php artisan tinker --execute="echo DB::table('hpbrain_kg_graph_outbox')->where('status','PENDING')->count();" 2>/dev/null | tail -1 | tr -d '\r\n')
  echo "$(date '+%H:%M:%S') remaining=$remaining"
  if [ -z "$remaining" ] || [ "$remaining" -le 0 ]; then
    echo "ALL DONE"
    break
  fi
  env GRAPH_DRIVER=neo4j GRAPH_NEO4J_WRITES_ENABLED=true php artisan graph:drain --once --limit=750 2>&1
done
