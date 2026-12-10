#!/usr/bin/env bash
# Export selectivo cifrado de respaldo; NO modifica MariaDB.
# Requiere un manifiesto de PKs de filas revisado después del preflight real.
# Formato: table<TAB>primary_key_column<TAB>comma_separated_positive_ids
# El manifiesto se ordena PADRE-PRIMERO para restauración FK. Dumps y manifiesto
# quedan cifrados con una clave pública institucional existente.
set -euo pipefail
umask 077

readonly DATABASE='bd_admongas_v2_preprod'

fail() { printf 'BACKUP_REFUSED: %s\n' "$1" >&2; exit 78; }

[[ $# -eq 3 ]] || fail 'uso: 02_INTERLOMAS_BACKUP.sh <defaults-extra-file> <reviewed-pk-manifest.tsv> <private-output-dir>'
defaults_file=$1
manifest_file=$2
output_dir=$3

[[ -f "$defaults_file" && ! -L "$defaults_file" ]] || fail 'archivo de opciones ausente o symlink'
[[ -f "$manifest_file" && ! -L "$manifest_file" ]] || fail 'manifiesto ausente o symlink'
[[ "$(stat -c '%u' "$defaults_file")" == "$(id -u)" ]] || fail 'el archivo de opciones no pertenece al usuario ejecutor'
mode=$(stat -c '%a' "$defaults_file")
(( (8#$mode & 077) == 0 )) || fail 'el archivo de opciones debe ser privado (sin permisos group/other)'
[[ -n "${CHECADOR_EXPECTED_TARGET_IDENTITY:-}" ]] || fail 'defina CHECADOR_EXPECTED_TARGET_IDENTITY con la identidad exacta obtenida del preflight; no se conecta sin ella'
[[ "${CHECADOR_BACKUP_RECIPIENT_FINGERPRINT:-}" =~ ^[A-Fa-f0-9]{40,64}$ ]] || fail 'defina CHECADOR_BACKUP_RECIPIENT_FINGERPRINT con fingerprint institucional aprobado'

for tool in mariadb mariadb-dump sha256sum gpg; do command -v "$tool" >/dev/null 2>&1 || fail "falta herramienta $tool"; done
gpg --batch --with-colons --list-keys "$CHECADOR_BACKUP_RECIPIENT_FINGERPRINT" 2>/dev/null \
  | awk -F: -v expected="${CHECADOR_BACKUP_RECIPIENT_FINGERPRINT,,}" '$1=="fpr" { f=tolower($10); if (f==expected) ok=1 } END { exit !ok }' \
  || fail 'la clave pública de respaldo no coincide con el fingerprint aprobado'

identity_sql="START TRANSACTION READ ONLY; SELECT CONCAT_WS(CHAR(9),DATABASE(),@@hostname,@@port,@@socket,@@datadir,CURRENT_USER()); ROLLBACK;"
identity=$(mariadb --defaults-extra-file="$defaults_file" --database="$DATABASE" --batch --skip-column-names --execute="$identity_sql") || fail 'falló la conexión/readback del servidor esperado'
[[ "$identity" == "$CHECADOR_EXPECTED_TARGET_IDENTITY" ]] || fail 'la identidad conectada no coincide exactamente con la esperada; no se generó respaldo'

if [[ -e "$output_dir" ]]; then
  [[ -d "$output_dir" && ! -L "$output_dir" ]] || fail 'la ruta de salida debe ser un directorio normal, no symlink'
  [[ "$(stat -c '%u' "$output_dir")" == "$(id -u)" ]] || fail 'el directorio de salida no pertenece al usuario ejecutor'
  [[ -z "$(find "$output_dir" -mindepth 1 -maxdepth 1 -print -quit)" ]] || fail 'el directorio de salida debe estar vacío para evitar sobrescrituras'
else
  mkdir -m 700 -- "$output_dir"
fi
chmod 700 -- "$output_dir"

gpg --batch --yes --trust-model always --recipient "$CHECADOR_BACKUP_RECIPIENT_FINGERPRINT" \
  --output "$output_dir/approved-pk-manifest.tsv.gpg" --encrypt "$manifest_file" \
  || fail 'falló cifrado del manifiesto; no continúe'
chmod 600 -- "$output_dir/approved-pk-manifest.tsv.gpg"
index_tmp="$output_dir/.backup-index.tsv.tmp"
printf 'file\ttable\tverified_rows\tprimary_key_ids\n' > "$index_tmp"
chmod 600 "$index_tmp"

row_no=0
IFS=$'\t' read -r header_table header_pk header_ids < "$manifest_file" || fail 'manifiesto vacío'
[[ "$header_table" == 'table' && "$header_pk" == 'primary_key_column' \
   && "$header_ids" == 'comma_separated_positive_ids' ]] || fail 'encabezado del manifiesto inválido'
while IFS=$'\t' read -r table pk ids || [[ -n "${table:-}${pk:-}${ids:-}" ]]; do
  [[ -z "${table:-}" || "$table" == \#* ]] && continue
  [[ "$table" =~ ^[A-Za-z0-9_]+$ && "$pk" =~ ^[A-Za-z0-9_]+$ ]] || fail 'identificador de tabla/PK inválido'
  [[ "$ids" =~ ^[1-9][0-9]*(,[1-9][0-9]*)*$ ]] || fail "lista de IDs inválida para $table"
  [[ "$(printf '%s' "$ids" | tr ',' '\n' | sort -nu | paste -sd, -)" == "$ids" ]] || fail "IDs repetidos o no ordenados para $table"

  meta_sql="START TRANSACTION READ ONLY; SELECT COUNT(*) FROM information_schema.COLUMNS c JOIN information_schema.TABLES t ON t.TABLE_SCHEMA=c.TABLE_SCHEMA AND t.TABLE_NAME=c.TABLE_NAME WHERE c.TABLE_SCHEMA=DATABASE() AND c.TABLE_NAME='$table' AND c.COLUMN_NAME='$pk' AND c.COLUMN_KEY='PRI' AND t.ENGINE='InnoDB' AND (SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE k WHERE k.CONSTRAINT_SCHEMA=DATABASE() AND k.TABLE_NAME='$table' AND k.CONSTRAINT_NAME='PRIMARY')=1; ROLLBACK;"
  valid_pk=$(mariadb --defaults-extra-file="$defaults_file" --database="$DATABASE" --batch --skip-column-names --execute="$meta_sql") || fail "falló verificación del esquema de $table"
  [[ "$valid_pk" == '1' ]] || fail "tabla/PK no existe o no es InnoDB/PK: $table.$pk"

  expected=$(printf '%s' "$ids" | tr ',' '\n' | wc -l | tr -d ' ')
  count_sql="START TRANSACTION READ ONLY; SELECT COUNT(*) FROM \`$table\` WHERE \`$pk\` IN ($ids); ROLLBACK;"
  actual=$(mariadb --defaults-extra-file="$defaults_file" --database="$DATABASE" --batch --skip-column-names --execute="$count_sql") || fail "no se pudo contar $table"
  [[ "$actual" == "$expected" ]] || fail "el manifiesto no coincide con las filas existentes de $table; esperado=$expected readback=$actual"

  file_name=$(printf '%03d_%s.sql' "$((row_no + 1))" "$table")
  tmp="$output_dir/.${file_name}.gpg.tmp"
  mariadb-dump --defaults-extra-file="$defaults_file" --single-transaction --skip-lock-tables \
    --no-create-info --complete-insert --hex-blob --skip-triggers --skip-add-locks \
    --skip-disable-keys --where="\`$pk\` IN ($ids)" "$DATABASE" "$table" \
    | gpg --batch --yes --trust-model always --recipient "$CHECADOR_BACKUP_RECIPIENT_FINGERPRINT" \
        --output "$tmp" --encrypt \
    || { rm -f -- "$tmp"; fail "mariadb-dump falló en $table"; }
  [[ -s "$tmp" ]] || { rm -f -- "$tmp"; fail "respaldo vacío para $table"; }
  file_name="$file_name.gpg"
  mv -- "$tmp" "$output_dir/$file_name"
  chmod 600 -- "$output_dir/$file_name"
  printf '%s\t%s\t%s\t%s\n' "$file_name" "$table" "$expected" "$ids" >> "$index_tmp"
  row_no=$((row_no + 1))
done < <(tail -n +2 -- "$manifest_file")

(( row_no > 0 )) || fail 'manifiesto sin entradas de tabla'
gpg --batch --yes --trust-model always --recipient "$CHECADOR_BACKUP_RECIPIENT_FINGERPRINT" \
  --output "$output_dir/backup-index.tsv.gpg" --encrypt "$index_tmp" \
  || fail 'falló cifrado del índice; no continúe'
rm -f -- "$index_tmp"
chmod 600 -- "$output_dir/backup-index.tsv.gpg"
( cd -- "$output_dir" && sha256sum -- *.gpg > SHA256SUMS )
chmod 600 -- "$output_dir/SHA256SUMS"
printf 'BACKUP_EXPORT_CREATED; TARGET_IDENTITY_MATCHED; ROW_COUNTS_VERIFIED; SHA256SUMS_CREATED.\n'
printf 'Backup rows and manifest are encrypted. Restore has NOT been tested by this script. Validate only in a disposable isolated MariaDB with a verified matching schema before any reset approval.\n'
