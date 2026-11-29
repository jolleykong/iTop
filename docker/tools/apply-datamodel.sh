#!/bin/sh
# 在 10.0.1.116 上重编译 iTop 数据模型以应用 production.delta.xml
# （当前：给 DBServer 增加 db_listener_ip 字段）
#
# 用法（root，在 10.0.1.116 上）：
#   sh /opt/itop/apply-datamodel.sh            # 正式执行
#   sh /opt/itop/apply-datamodel.sh --dry-run  # 只校验+干跑，不落盘
#
# 前提文件（由发布流程上传到 /opt/itop/）：
#   /opt/itop/production.delta.xml   —— 模型 delta 源
#   /opt/itop/mkcrop.php             —— 重编译参数生成器
#
# 回滚：脚本打印备份路径；回滚 = 恢复 env-production 目录 + 导入 SQL 备份 + 重启。
set -e

DRY=0
[ "$1" = "--dry-run" ] && DRY=1
TS=$(date +%Y%m%d-%H%M%S)
BKP=/root/itop-datamodel-bkp-$TS
cd /opt/itop

echo "=== [1/8] 备份 DB + env-production -> $BKP ==="
mkdir -p "$BKP"
docker exec itop-db sh -c 'exec mysqldump -u root -p"$MARIADB_ROOT_PASSWORD" --single-transaction --routines itop' \
  | gzip > "$BKP/itop.sql.gz"
tar czf "$BKP/env-production.tar.gz" -C /opt/itop env-production
echo "备份完成：$BKP（回滚时用）"

echo "=== [2/8] 清缓存/prev（关键！不清则 delta 被跳过或复用旧缓存）==="
# - <env>.delta.prev.xml 存在 → iTop 认为 delta 未变，跳过加载
# - cache-<env>* 若被 root 拥有 → www-data 无法清理，复用旧 expressioncache
# - env-<env>-build 残留 → 增量编译可能不重生成
docker exec -u root itop-web sh -c '
  rm -rf /var/www/html/env-production-build \
         /var/www/html/data/cache-production \
         /var/www/html/data/cache-production-build \
         /var/www/html/data/production.delta.prev.xml
  echo caches-cleared
'

echo "=== [3/8] 放 delta 到两个环境名（production + production-build）==="
docker cp /opt/itop/production.delta.xml itop-web:/var/www/html/data/production-build.delta.xml
docker cp /opt/itop/production.delta.xml itop-web:/var/www/html/data/production.delta.xml
docker exec -u root itop-web chown www-data:www-data \
  /var/www/html/data/production.delta.xml /var/www/html/data/production-build.delta.xml

echo "=== [4/8] 校验 delta XML ==="
docker exec -u 33 itop-web php -r '
  $x = simplexml_load_file("/var/www/html/data/production-build.delta.xml");
  if ($x === false) { fwrite(STDERR, "delta XML 解析失败\n"); exit(1); }
  echo "delta XML OK\n";
'

echo "=== [5/8] 生成重编译参数（从现有 config 读凭据，不打印）==="
docker cp /opt/itop/mkcrop.php itop-web:/tmp/mkcrop.php
docker exec -u root itop-web php /tmp/mkcrop.php /tmp/params-crop.xml
docker exec -u root itop-web chmod 644 /tmp/params-crop.xml

if [ "$DRY" = "1" ]; then
  echo "=== --dry-run：跳过正式编译（缓存已清、delta 已放，未重编译）==="
  exit 0
fi

echo "=== [6/8] 正式重编译（自动 ALTER TABLE 加列）==="
docker exec -u 33 itop-web php /var/www/html/setup/unattended-install/unattended-install.php \
  --param-file=/tmp/params-crop.xml 2>&1 | grep -iE 'permission denied|error|fail|compil|installed' || true

echo "=== [7/8] 重启 itop-web ==="
docker restart itop-web
sleep 7

echo "=== [8/8] 验证：列存在 + REST 可见 ==="
mysql -h127.0.0.1 -P23306 -uitop -pQueryMyPWD777 -D itop -N -e \
  "SHOW COLUMNS FROM dbserver LIKE 'db_listener_ip'" | head -1
set -a; . /opt/itop/.env; set +a
curl -s -X POST -d "auth_user=$ITOP_USER&auth_pwd=$ITOP_ADMIN_PWD" \
  --data-urlencode 'json_data={"operation":"core/get","class":"DBServer","output_fields":"id,db_listener_ip"}' \
  'http://127.0.0.1:8081/webservices/rest.php?version=1.3' \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); o=list((d.get("objects") or {}).values()); f=(o[0].get("fields",{}) if o else {}); print("REST field visible:", "db_listener_ip" in f)'
echo "完成。备份目录：$BKP"
