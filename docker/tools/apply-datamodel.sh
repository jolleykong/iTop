#!/bin/sh
# 在 10.0.1.116 上重编译 iTop 数据模型以应用 production.delta.xml
# （当前累计：db_listener_ip kkv-3.1.3 / DBCluster+dbcluster_id kkv-3.1.4 /
#   db_topology kkv-3.1.5 / DatacenterDevice.rack_u_start|rack_u_end kkv-3.1.6 /
#   AppService+AppServiceUsesDB 应用服务与多库依赖 kkv-3.1.7 /
#   VirtualMachine.power_state 电源状态 kkv-3.1.8）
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
# 2026-11-29：iTop 已切外置 MariaDB（kkv-3.1.1），内置 itop-db 容器不再存在，
# 备份必须走 aiops-mariadb 容器，否则 set -e 直接中断（本次踩到）。
set -a; . /opt/itop/.env; set +a
docker exec aiops-mariadb mysqldump -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" \
  --single-transaction --skip-triggers itop 2>/dev/null | gzip > "$BKP/itop.sql.gz"
gzip -t "$BKP/itop.sql.gz"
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
# 不 grep 过滤：曾因 `grep -iE 'error|fail|compil|installed'` 把
# "encountered installation issues!" 过滤掉，误判为成功（本次踩到）。
# 完整输出落文件，屏幕只看尾部，失败时退出码非 0 直接中断。
docker exec -u 33 itop-web php /var/www/html/setup/unattended-install/unattended-install.php \
  --param-file=/tmp/params-crop.xml > /tmp/setup-out.txt 2>&1 || {
    echo "!! 编译失败，完整输出如下（最后 60 行）："
    tail -60 /tmp/setup-out.txt
    exit 1
  }
tail -25 /tmp/setup-out.txt

echo "=== [7/8] 重启 itop-web ==="
docker restart itop-web
sleep 7

echo "=== [8/8] 验证：表/列存在 + REST 类可见 + 外键可读 ==="
echo "-- dbserver 新列 --"
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM dbserver LIKE 'dbcluster%'" | cut -f1
echo "-- dbserver.db_topology（kkv-3.1.5） --"
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM dbserver LIKE 'db_topology'" | cut -f1,2
echo "-- dbcluster 表 --"
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM dbcluster" 2>/dev/null | cut -f1 | tr '\n' ' '
echo
echo "-- datacenterdevice 结构化 U 位（kkv-3.1.6） --"
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM datacenterdevice LIKE 'rack\_u\_%'" | cut -f1,2
echo
echo "-- REST：DBCluster 类是否可见（权限/模型） --"
curl -s -X POST -d "auth_user=$ITOP_USER&auth_pwd=$ITOP_ADMIN_PWD" \
  --data-urlencode 'json_data={"operation":"core/get","class":"DBCluster","key":"SELECT DBCluster","output_fields":"id,name,listener_ip,cluster_type"}' \
  'http://127.0.0.1:8081/webservices/rest.php?version=1.3' \
  | python3 -c 'import json,sys; d=json.load(sys.stdin); print("  code=%s message=%s" % (d.get("code"), d.get("message")))'
echo "-- REST：DBServer 新外键是否可读 --"
curl -s -X POST -d "auth_user=$ITOP_USER&auth_pwd=$ITOP_ADMIN_PWD" \
  --data-urlencode 'json_data={"operation":"core/get","class":"DBServer","key":"SELECT DBServer","output_fields":"id,name,dbcluster_id,dbcluster_name,db_topology"}' \
  'http://127.0.0.1:8081/webservices/rest.php?version=1.3' \
  | python3 -c '
import json,sys
d=json.load(sys.stdin)
o=list((d.get("objects") or {}).values())
f=(o[0].get("fields",{}) if o else {})
print("  objects=%d  dbcluster_id visible=%s  dbcluster_name visible=%s  db_topology 示例=%s" %
      (len(o), "dbcluster_id" in f, "dbcluster_name" in f, f.get("db_topology")))'
echo "-- REST：Server 的结构化 U 位是否可读 --"
curl -s -X POST -d "auth_user=$ITOP_USER&auth_pwd=$ITOP_ADMIN_PWD" \
  --data-urlencode 'json_data={"operation":"core/get","class":"Server","key":"SELECT Server","output_fields":"id,name,rack_id,rack_u_start,rack_u_end"}' \
  'http://127.0.0.1:8081/webservices/rest.php?version=1.3' \
  | python3 -c '
import json,sys
d=json.load(sys.stdin)
o=list((d.get("objects") or {}).values())
f=(o[0].get("fields",{}) if o else {})
print("  code=%s objects=%d  rack_u_start visible=%s  rack_u_end visible=%s" %
      (d.get("code"), len(o), "rack_u_start" in f, "rack_u_end" in f))'
echo "-- virtualmachine.power_state（kkv-3.1.8） --"
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM virtualmachine LIKE 'power_state'" | cut -f1,2
echo "-- REST：VirtualMachine.power_state 是否可读 --"
curl -s -X POST -d "auth_user=$ITOP_USER&auth_pwd=$ITOP_ADMIN_PWD" \
  --data-urlencode 'json_data={"operation":"core/get","class":"VirtualMachine","key":"SELECT VirtualMachine","output_fields":"id,name,status,power_state"}' \
  'http://127.0.0.1:8081/webservices/rest.php?version=1.3' \
  | python3 -c '
import json,sys
from collections import Counter
d=json.load(sys.stdin)
o=list((d.get("objects") or {}).values())
f=(o[0].get("fields",{}) if o else {})
print("  code=%s objects=%d  power_state visible=%s" % (d.get("code"), len(o), "power_state" in f))
print("  power_state 分布=%s" % dict(Counter(x.get("fields",{}).get("power_state") for x in o)))'
echo "-- Appservice 表与多库依赖中间表（kkv-3.1.7） --"
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM appservice" 2>/dev/null | cut -f1 | tr '\n' ' '
echo
mysql -h127.0.0.1 -P23306 -u"$ITOP_DB_USER" -p"$ITOP_DB_PASS" -D itop -N -e \
  "SHOW COLUMNS FROM appserviceusesdb" 2>/dev/null | cut -f1 | tr '\n' ' '
echo
echo "-- REST：AppService 类与字段可读 --"
curl -s -X POST -d "auth_user=$ITOP_USER&auth_pwd=$ITOP_ADMIN_PWD" \
  --data-urlencode 'json_data={"operation":"core/get","class":"AppService","key":"SELECT AppService","output_fields":"id,name,host_name,monitored,source,data_layer,dbservers_list"}' \
  'http://127.0.0.1:8081/webservices/rest.php?version=1.3' \
  | python3 -c '
import json,sys
d=json.load(sys.stdin)
o=list((d.get("objects") or {}).values())
f=(o[0].get("fields",{}) if o else {})
print("  code=%s objects=%d  host_name visible=%s  monitored visible=%s  dbservers_list visible=%s" %
      (d.get("code"), len(o), "host_name" in f, "monitored" in f, "dbservers_list" in f))'
echo "完成。备份目录：$BKP"
