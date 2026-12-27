#!/usr/bin/env bash
set -Eeuo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."
revision=$(git rev-parse HEAD)
tag=$(git rev-parse --short=7 HEAD)
imagen="vidrieria-maradiaga:preprod-proyectos-$tag"
base="$HOME/vidrieria-preprod"
sitio=vidrieria-preprod.devfortress.dev
contenedor=vidrieria-maradiaga-preprod
migracion=database/migrations/2026_12_27_000001_unify_project_collections_in_sales.php
credenciales=
candidato=
anterior=
reemplazando=0

finalizar() {
  resultado=$?
  trap - EXIT
  if [[ -n "$credenciales" ]]; then
    rm -f "$credenciales"
  fi
  if [[ -n "$candidato" ]]; then
    sudo docker stop "$candidato" >/dev/null || true
  fi
  if (( reemplazando == 1 && resultado != 0 )); then
    echo 'Restaurando el contenedor anterior de preproducción.' >&2
    actual=$(sudo docker inspect --format '{{.Id}}' "$contenedor" 2>/dev/null || true)
    if [[ -n "$actual" && "$actual" != "$anterior" ]]; then
      sudo docker logs --tail 25 "$actual" >&2 || true
      sudo docker rm -f "$actual"
    fi
    if [[ "$actual" != "$anterior" ]]; then
      sudo docker rename "$anterior" "$contenedor"
    fi
    sudo docker start "$anterior"
  fi
  exit "$resultado"
}
trap finalizar EXIT

test "$(hostname -s)" = optiplex-apps
test -r "$base/app.env"
sudo -v
proxy=$(sudo docker network inspect bridge --format '{{(index .IPAM.Config 0).Gateway}}')
test -n "$proxy"
entorno=(
  --add-host optiplex-db:192.168.0.51 --env-file "$base/app.env"
  -e DB_CONNECTION=sqlsrv -e DB_URL= -e DB_HOST=optiplex-db
  -e DB_DATABASE=DB_VidrieriaMaradiaga_Preprod -e "APP_URL=https://$sitio"
  -e "VIDRIERIA_TRUSTED_PROXY=$proxy" -e VIDRIERIA_RUN_DB_SETUP=0
  -e VIDRIERIA_ENCRYPT_RESPONSES=true
)

estado_migracion() {
  sudo docker run --rm "${entorno[@]}" --entrypoint php "$imagen" \
    artisan migrate:status --path="$migracion" --no-ansi
}

verificar() {
  test "$(sudo docker image inspect --format '{{index .Config.Labels "org.opencontainers.image.revision"}}' "$imagen")" = "$revision"
  estado=$(estado_migracion)
  printf '%s\n' "$estado"
  grep -q 'unify_project_collections_in_sales.*Ran' <<< "$estado"
  sudo docker run --rm "${entorno[@]}" --entrypoint php "$imagen" -r '
    require "vendor/autoload.php";
    $app = require "bootstrap/app.php";
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    $db = Illuminate\Support\Facades\DB::connection();
    $preprod = $db->selectOne("SELECT DB_NAME() AS name")->name;
    if ($preprod !== "DB_VidrieriaMaradiaga_Preprod") {
        throw new RuntimeException("La conexión no apunta a preproducción.");
    }
    $legacy = $db->table("sold_project_payments as previous")
        ->whereNotExists(fn ($query) => $query->selectRaw("1")->from("sales_payments as current")
            ->whereColumn("current.project_operation_key", "previous.operation_key")
            ->whereColumn("current.project_id", "previous.project_id")
            ->whereColumn("current.amount", "previous.amount"))
        ->count();
    $orphaned = $db->table("sales_payments")->whereNull("sale_id")->whereNull("project_id")->count();
    if ($legacy !== 0 || $orphaned !== 0) {
        throw new RuntimeException("Hay cobros sin trasladar o sin un documento asociado.");
    }
    printf("Base: %s. Cobros anteriores conciliados; %d cobros de proyecto en Ventas.\n",
        $preprod, $db->table("sales_payments")->whereNotNull("project_id")->count());
  '
}

esperar_http() {
  puerto=$1
  for intento in {1..20}; do
    if curl -fsS --max-time 3 -o /dev/null -H "Host: $sitio" \
      -H 'X-Forwarded-Proto: https' "http://127.0.0.1:$puerto/up" 2>/dev/null; then
      return 0
    fi
    sleep 2
  done
  return 1
}

case "${1:-}" in
  preparar)
    test -r "$base/sql-ca/optiplex-sql-ca.crt"
    sudo docker build --build-arg VIDRIERIA_OBFUSCATE_FRONTEND=1 -t "${imagen}-base" .
    sudo docker build -f - -t "$imagen" "$base/sql-ca" <<DOCKERFILE
FROM ${imagen}-base
COPY optiplex-sql-ca.crt /usr/local/share/ca-certificates/optiplex-sql-ca.crt
RUN update-ca-certificates
LABEL org.opencontainers.image.revision=$revision
DOCKERFILE
    if estado=$(estado_migracion) && grep -q 'unify_project_collections_in_sales.*Pending' <<< "$estado"; then
      umask 077
      credenciales=$(mktemp)
      read -r -s -p 'Contraseña SQL de sa: ' clave </dev/tty
      printf '\n'
      test -n "$clave"
      printf 'DB_USERNAME=sa\nDB_PASSWORD=%s\n' "$clave" > "$credenciales"
      unset clave
      sudo docker run --rm "${entorno[@]}" --env-file "$credenciales" --entrypoint php "$imagen" \
        artisan migrate --path="$migracion" --force
      rm -f "$credenciales"
      credenciales=
    fi
    verificar
    candidato=$(sudo docker run -d --rm "${entorno[@]}" -p 127.0.0.1:18086:10000 "$imagen")
    if ! esperar_http 18086; then
      sudo docker logs --tail 25 "$candidato" >&2 || true
      exit 1
    fi
    sudo docker exec "$candidato" php artisan route:list --path=projects
    printf 'Imagen %s y base de preproducción verificadas.\n' "$tag"
    ;;
  activar)
    verificar
    anterior=$(sudo docker inspect --format '{{.Id}}' "$contenedor")
    test "$(sudo docker inspect --format '{{.State.Running}}' "$anterior")" = true
    respaldo="$contenedor-anterior-$(date +%Y%m%d-%H%M%S)"
    reemplazando=1
    sudo docker stop "$anterior"
    sudo docker rename "$anterior" "$respaldo"
    sudo docker run -d --name "$contenedor" --restart unless-stopped \
      "${entorno[@]}" -p 127.0.0.1:18084:10000 "$imagen"
    esperar_http 18084
    sudo docker exec "$contenedor" php artisan route:list --path=projects
    reemplazando=0
    printf 'Preproducción activa con %s. Contenedor anterior: %s\n' "$tag" "$respaldo"
    ;;
  *)
    echo 'Uso: bash docker/proyectos-preprod.sh preparar|activar' >&2
    exit 2
    ;;
esac
