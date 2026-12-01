<?php
/**
 * cmdb-sync 一次性供给（iTop 原生通道版）
 * 在 itop-web 镜像内以 CLI 运行，用 MetaModel 原生 API 创建：
 *   Organization（如缺）+ 3 个 Synchro Data Source（幂等，存在即跳过）
 * 由 compose 的 provision 服务调用：
 *   php provision_ds.php --auth_user=admin --auth_pwd=... --org=ITOPS
 * REST 建 linkedset 无法区分子类（SynchroAttribute/SynchroAttExtKey），
 * 故数据源创建走本脚本（原生 API 可精确控制子类）。
 */

use Combodo\iTop\Application\WebPage\CLIPage;

require_once(__DIR__ . '/../approot.inc.php');
require_once(APPROOT . '/application/application.inc.php');
require_once(APPROOT . '/application/startup.inc.php');

if (!utils::IsModeCLI()) {
    die("CLI only\n");
}
utils::UseParamFile();

$sAuthUser = utils::ReadParam('auth_user', null, true, 'raw_data');
$sAuthPwd = utils::ReadParam('auth_pwd', null, true, 'raw_data');
$sOrgName = utils::ReadParam('org', 'ITOPS', true, 'raw_data');

if ($sAuthUser === null || (string)$sAuthPwd === '') {
    echo "[provision-ds] SKIP: --auth_user/--auth_pwd not provided (fill /opt/itop/.env)\n";
    exit(0);
}
if (!UserRights::CheckCredentials($sAuthUser, $sAuthPwd)) {
    echo "[provision-ds] FAILED: invalid credentials for '$sAuthUser'\n";
    exit(1);
}
UserRights::Login($sAuthUser);
echo "[provision-ds] logged in as $sAuthUser\n";

// 与 sync.py build_rows 的列保持一致
$aDsDefs = [
    [
        'name' => 'zbx-brands',
        'scope_class' => 'Brand',
        'desc' => 'Zabbix inventory vendor -> Brand dictionary (auto-maintained by zbx2itop)',
        'delete_policy' => 'ignore',
        // Brand 是 Typology 全局字典，无 org_id 字段
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
        ],
    ],
    [
        'name' => 'zbx-models',
        'scope_class' => 'Model',
        'desc' => 'Zabbix inventory model -> Model dictionary (brand_id reconciled by Brand name)',
        'delete_policy' => 'ignore',
        // Model 同为 Typology 全局字典，无 org_id 字段；type 为必填枚举（设备类型）
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'type', 'reconcile' => false, 'update' => true],
            ['attcode' => 'brand_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
        ],
    ],
    [
        'name' => 'zbx-vms',
        'scope_class' => 'VirtualMachine',
        'desc' => 'Zabbix host sync -> VirtualMachine (VMware Guest template, vCenter confirmed)',
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'org_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'status', 'reconcile' => false, 'update' => true],
            ['attcode' => 'managementip', 'reconcile' => false, 'update' => true],
            ['attcode' => 'description', 'reconcile' => false, 'update' => true],
            // power_state（kkv-3.1.8）：vCenter runtime.powerState 的落点，
            // 让「已关闭」在 CMDB 里可见，而不是靠名字（[暂时关机]xxx）表达。
            // 不设 reconcile：它是运行态，随时变化，不能参与身份对账。
            ['attcode' => 'power_state', 'reconcile' => false, 'update' => true],
            // virtualhost_id 必填：宿主线索缺失期统一指向占位宿主
            ['attcode' => 'virtualhost_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
        ],
    ],
    [
        'name' => 'zbx-hypervisors',
        'scope_class' => 'Hypervisor',
        'desc' => 'Zabbix host sync -> Hypervisor (VMware Hypervisor LLD / ESXi SNMP; VM.virtualhost_id real target)',
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'org_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'status', 'reconcile' => false, 'update' => true],
            ['attcode' => 'description', 'reconcile' => false, 'update' => true],
            // v3.15: 宿主按 SN 挂物理机（svr-MGMT-* Server CI，按 name 解析）
            ['attcode' => 'server_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
        ],
    ],
    [
        'name' => 'zbx-dbservers',
        'scope_class' => 'DBServer',
        'desc' => 'Zabbix host sync -> DBServer (Oracle/MySQL by ODBC, linked to host via {$ORACLE.HOST})',
        // DBServer.status 枚举是定制的 active/inactive（无 obsolete）：
        // 淘汰值必须是 inactive，否则引擎 Job1 每轮都撞枚举行级报错、旧对象永不淘汰
        'delete_policy_update' => 'status:inactive',
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'org_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            // status 必须登记且 update=true：定制枚举 active/inactive，
            // delete_policy_update=status:inactive 要有初值才能正确淘汰。
            // 线上此前 112/114 台 status=NULL 的根因就是本字段没进 DS。
            ['attcode' => 'status', 'reconcile' => false, 'update' => true],
            // system_id 必填：承载 FunctionalCI（由 inventory.name 精确反查 OS host 得出）
            ['attcode' => 'system_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            // db_listener_ip（2026-11-29）：DB 的 ODBC 监听地址（RAC SCAN IP），
            // 由 delta 模型给 DBServer 新增的文本字段。update=true 让 Synchro 写入，
            // 不设 reconcile（非身份字段）。回环/空值 cipipe 侧留空，不覆盖已有值由
            // itop_load 的 _sql_val 兜底。
            ['attcode' => 'db_listener_ip', 'reconcile' => false, 'update' => true],
        ],
    ],
    [
        'name' => 'zbx-servers',
        'scope_class' => 'Server',
        'desc' => 'Zabbix host sync -> Server (physical/BMC/ESXi hosts; agent-only marked phys:unverified)',
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'org_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'status', 'reconcile' => false, 'update' => true],
            ['attcode' => 'managementip', 'reconcile' => false, 'update' => true],
            ['attcode' => 'serialnumber', 'reconcile' => false, 'update' => true],
            ['attcode' => 'brand_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'model_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'description', 'reconcile' => false, 'update' => true],
        ],
    ],
    [
        'name' => 'zbx-network',
        'scope_class' => 'NetworkDevice',
        'desc' => 'Zabbix host sync -> NetworkDevice (SNMP-only hosts)',
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'org_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'status', 'reconcile' => false, 'update' => true],
            ['attcode' => 'managementip', 'reconcile' => false, 'update' => true],
            ['attcode' => 'serialnumber', 'reconcile' => false, 'update' => true],
            ['attcode' => 'brand_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'model_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'networkdevicetype_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
        ],
    ],
    [
        'name' => 'zbx-storage',
        'scope_class' => 'StorageSystem',
        'desc' => 'Zabbix host sync -> StorageSystem (name-pattern storage hosts)',
        'attrs' => [
            ['attcode' => 'name', 'reconcile' => true, 'update' => true],
            ['attcode' => 'org_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'status', 'reconcile' => false, 'update' => true],
            ['attcode' => 'managementip', 'reconcile' => false, 'update' => true],
            ['attcode' => 'serialnumber', 'reconcile' => false, 'update' => true],
            ['attcode' => 'brand_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
            ['attcode' => 'model_id', 'reconcile' => false, 'update' => true, 'extkey' => true],
        ],
    ],
];

function findByOQL($sOql)
{
    $oSearch = DBSearch::FromOQL($sOql);
    $oSet = new DBObjectSet($oSearch);
    return $oSet->Fetch();
}

// 1. Organization
$oOrg = findByOQL("SELECT Organization WHERE name='" . $sOrgName . "'");
if ($oOrg === null) {
    $oOrg = MetaModel::NewObject('Organization');
    $oOrg->Set('name', $sOrgName);
    $oOrg->Set('status', 'active');
    $iOrgId = $oOrg->DBInsert();
    echo "[provision-ds] Organization '$sOrgName' created id=$iOrgId\n";
} else {
    echo "[provision-ds] Organization '$sOrgName' exists id=" . $oOrg->GetKey() . "\n";
}

// 1.5 占位宿主（VirtualMachine.virtualhost_id / DBServer.system_id 必填；
//     宿主线索补齐前的统一归属桶）
function ensurePlaceholder($sClass, $oOrg, $sName, $sDesc)
{
    $o = findByOQL("SELECT $sClass WHERE name='" . $sName . "'");
    if ($o !== null) {
        echo "[provision-ds] placeholder $sClass '$sName' exists id=" . $o->GetKey() . "\n";
        return;
    }
    $o = MetaModel::NewObject($sClass);
    $o->Set('name', $sName);
    $o->Set('org_id', $oOrg->GetKey());
    if (MetaModel::IsValidAttCode($sClass, 'status')) {
        $o->Set('status', 'implementation');  // Cloud 等非 PhysicalDevice 子类无 status 字段
    }
    $o->Set('description', $sDesc);
    $iId = $o->DBInsert();
    echo "[provision-ds] placeholder $sClass '$sName' created id=$iId\n";
}
// VirtualMachine.virtualhost_id 目标类为 VirtualHost（抽象）——占位用具体类 Hypervisor
ensurePlaceholder('Hypervisor', $oOrg, 'ZBX-VM-Unassigned-Host',
    '占位虚拟化宿主：Zabbix VMware discovery 未提供 VM->宿主线索，宿主信息补齐前 VM 统一挂接于此（由 zbx2itop 自动维护）');
// 公有云资源（zbx tag virt=ecs）宿主为 Cloud 平台
ensurePlaceholder('Cloud', $oOrg, 'ZBX-Cloud-Unassigned',
    '占位公有云平台：公有云资源（ECS 等）的账号/区域线索补齐前统一挂接于此（由 zbx2itop 自动维护）');
ensurePlaceholder('Server', $oOrg, 'ZBX-DB-Host-Unassigned',
    '占位宿主：DB 实例的承载 OS 在 Zabbix 未单独纳管或无法通过 {$ORACLE.HOST}/IP 解析，治理补齐后自动迁移（由 zbx2itop 自动维护）');

// 2. Synchro Data Sources
foreach ($aDsDefs as $aDef) {
    $oExisting = findByOQL("SELECT SynchroDataSource WHERE name='" . $aDef['name'] . "'");
    if ($oExisting !== null) {
        echo "[provision-ds] DS '{$aDef['name']}' exists id=" . $oExisting->GetKey() . "\n";
        continue;
    }

    $oUser = findByOQL("SELECT User WHERE login='" . $sAuthUser . "'");
    if ($oUser === null) {
        echo "[provision-ds] FAILED: owner user '$sAuthUser' not found\n";
        exit(1);
    }

    $oDS = MetaModel::NewObject('SynchroDataSource');
    $oDS->Set('name', $aDef['name']);
    $oDS->Set('description', $aDef['desc']);
    $oDS->Set('status', 'production');
    $oDS->Set('user_id', $oUser->GetKey());
    $oDS->Set('scope_class', $aDef['scope_class']);
    $oDS->Set('scope_restriction', '');
    $oDS->Set('delete_policy', $aDef['delete_policy'] ?? 'update');
    if (($aDef['delete_policy'] ?? 'update') === 'update') {
        // 淘汰值按目标类枚举定制：
        // - DBServer 的 status 枚举是 active/inactive（无 obsolete），写 obsolete 会撞枚举报错
        //   → 其余类（Server/VM/Hypervisor/NetworkDevice/StorageSystem）用标准 status:obsolete
        // - 字典类（Brand/Model）无 status 字段，不能走 status:obsolete，用 ignore
        $oDS->Set('delete_policy_update', $aDef['delete_policy_update'] ?? 'status:obsolete');
    }
    $oDS->Set('full_load_periodicity', 0);
    // 不传 attribute_list：iTop 会自动为 scope_class 全属性生成默认映射行，
    // 随后按本定义逐行归一化（与 UI 表单编辑等效）
    $iDsId = $oDS->DBInsert();
        echo "[provision-ds] DS '{$aDef['name']}' created id=$iDsId target={$aDef['scope_class']}\n";
}

// 2.5 full_load_periodicity 必须 > 0：引擎在 exec-only 阶段（periodicity=0）会跳过
//     disappeared->obsolete 处理（LimitDate=1970）。
//
//     P0 修正（2026-11-29）：原值写死 600，而生产同步周期是 14400，任何额外一次
//     synchro_exec 都可能把距上次 touch >600s 的整批对象判 disappeared。
//
//     新规则（单一权威源 = cipipe 配置中心）：
//       · 新建 DS（当前值 0）：用环境变量 SYNC_FULL_LOAD_PERIODICITY /
//         SYNC_INTERVAL_SECONDS（默认 14400）初始化；
//       · 已有 DS（当前值 > 0）：**不覆盖**。运行期调整一律从 cipipe web
//         配置中心「应用到 iTop」用 REST 改，provision 重跑不得冲掉；
//       · 仅当显式设置 SYNC_FULL_LOAD_PERIODICITY 环境变量时才强制归一化
//         （灾难恢复/全新环境引导用）。
$iEnvPeriodicity = (int)(getenv('SYNC_FULL_LOAD_PERIODICITY') ?: 0);
$iEnvInterval = (int)(getenv('SYNC_INTERVAL_SECONDS') ?: 0);
$iLoadPeriodicity = $iEnvPeriodicity > 0 ? $iEnvPeriodicity
                  : ($iEnvInterval > 0 ? $iEnvInterval : 14400);
foreach ($aDsDefs as $aDef) {
    $oDS = findByOQL("SELECT SynchroDataSource WHERE name='" . $aDef['name'] . "'");
    if ($oDS === null) {
        continue;
    }
    $iCurrent = (int)$oDS->Get('full_load_periodicity');
    $bForce = $iEnvPeriodicity > 0;
    if ($iCurrent <= 0 || ($bForce && $iCurrent !== $iLoadPeriodicity)) {
        $oDS->Set('full_load_periodicity', $iLoadPeriodicity);
        $oDS->DBUpdate();
        echo "[provision-ds] DS '{$aDef['name']}' full_load_periodicity {$iCurrent} -> {$iLoadPeriodicity}\n";
    }
}

// 2.6 delete_policy_update 幂等归一化：已有 DS 的淘汰值必须与目标类枚举匹配。
//     DBServer 定制枚举 active/inactive（无 obsolete）——若 DS 仍是 status:obsolete，
//     引擎 Job1 每轮淘汰都会撞枚举行级报错，disappeared 对象永远残留。
$sWantedPolicyUpdate = 'status:obsolete';
foreach ($aDsDefs as $aDef) {
    $oDS = findByOQL("SELECT SynchroDataSource WHERE name='" . $aDef['name'] . "'");
    if ($oDS === null || ($aDef['delete_policy'] ?? 'update') !== 'update') {
        continue;
    }
    $sWanted = $aDef['delete_policy_update'] ?? $sWantedPolicyUpdate;
    if ($oDS->Get('delete_policy_update') !== $sWanted) {
        $oDS->Set('delete_policy_update', $sWanted);
        $oDS->DBUpdate();
        echo "[provision-ds] DS '{$aDef['name']}' delete_policy_update -> {$sWanted}\n";
    }
}

// ── 归一化映射行（对已存在/新建的数据源都执行，幂等）────────────────
foreach ($aDsDefs as $aDef) {
    $oDS = findByOQL("SELECT SynchroDataSource WHERE name='" . $aDef['name'] . "'");
    if ($oDS === null) {
        continue;
    }
    $iDsId = $oDS->GetKey();
    $oSearch = DBSearch::FromOQL("SELECT SynchroAttribute WHERE sync_source_id=$iDsId");
    $oRows = new DBObjectSet($oSearch);
    if ($oRows->Count() == 0) {
        // 历史 DS 可能因创建时 attribute_list 非空但条目失效而缺映射行——删除重建触发自动生成
        echo "[provision-ds] DS '{$aDef['name']}' has 0 attribute rows -> recreating\n";
        $oDS->DBDelete();
        $oUser2 = findByOQL("SELECT User WHERE login='" . $sAuthUser . "'");
        $oDS = MetaModel::NewObject('SynchroDataSource');
        $oDS->Set('name', $aDef['name']);
        $oDS->Set('description', $aDef['desc']);
        $oDS->Set('status', 'production');
        $oDS->Set('user_id', $oUser2->GetKey());
        $oDS->Set('scope_class', $aDef['scope_class']);
        $oDS->Set('scope_restriction', '');
        $oDS->Set('delete_policy', $aDef['delete_policy'] ?? 'update');
        if (($aDef['delete_policy'] ?? 'update') === 'update') {
            $oDS->Set('delete_policy_update', $aDef['delete_policy_update'] ?? 'status:obsolete');
        }
        $oDS->Set('full_load_periodicity', $iLoadPeriodicity);
        $iDsId = $oDS->DBInsert();
        echo "[provision-ds] DS '{$aDef['name']}' recreated id=$iDsId\n";
        $oRows = new DBObjectSet(DBSearch::FromOQL("SELECT SynchroAttribute WHERE sync_source_id=$iDsId"));
    }
    $iChanged = 0;
    // 先收集现有映射行（attcode => row）
    $aExisting = [];
    while ($oAtt = $oRows->Fetch()) {
        $aExisting[$oAtt->Get('attcode')] = $oAtt;
    }
    // v3.6: 定义中存在但映射行缺失的 attr —— 直接创建映射行
    // （staged 表列在 DS 创建时已按 scope_class 全属性生成，无需重建 DS）
    foreach ($aDef['attrs'] as $a) {
        if (isset($aExisting[$a['attcode']])) {
            continue;
        }
        $sClass = (!empty($a['extkey'])) ? 'SynchroAttExtKey' : 'SynchroAttribute';
        $oNew = MetaModel::NewObject($sClass);
        $oNew->Set('sync_source_id', $iDsId);
        $oNew->Set('attcode', $a['attcode']);
        $oNew->Set('reconcile', (bool)$a['reconcile']);
        $oNew->Set('update', (bool)$a['update']);
        if ($sClass === 'SynchroAttExtKey') {
            $oNew->Set('reconciliation_attcode', 'name');
        }
        $oNew->DBInsert();
        echo "[provision-ds] DS '{$aDef['name']}' added missing attr '{$a['attcode']}' ($sClass)\n";
        $iChanged++;
    }
    foreach ($aExisting as $sCode => $oAtt) {
        $aMy = null;
        foreach ($aDef['attrs'] as $a) {
            if ($a['attcode'] === $sCode) { $aMy = $a; break; }
        }
        if ($aMy === null) {
            // 未纳入映射的属性：不参与对账、不更新（CSV 不含该列本就不会更新，保险起见关掉）
            if ($oAtt->Get('reconcile') || $oAtt->Get('update')) {
                $oAtt->Set('reconcile', false);
                $oAtt->Set('update', false);
                $oAtt->DBUpdate();
                $iChanged++;
            }
            continue;
        }
        if ($oAtt->Get('finalclass') === 'SynchroAttExtKey') {
            if ($oAtt->Get('reconciliation_attcode') !== 'name') {
                $oAtt->Set('reconciliation_attcode', 'name'); // 外键按目标对象 name 对账（Organization/Model）
                $oAtt->DBUpdate();
                $iChanged++;
            }
        }
        if ((bool)$oAtt->Get('reconcile') !== (bool)$aMy['reconcile'] || (bool)$oAtt->Get('update') !== (bool)$aMy['update']) {
            $oAtt->Set('reconcile', $aMy['reconcile']);
            $oAtt->Set('update', $aMy['update']);
            $oAtt->DBUpdate();
            $iChanged++;
        }
    }
    echo "[provision-ds] DS '{$aDef['name']}' normalized (rows changed: $iChanged)\n";
}

echo "[provision-ds] ALL DONE\n";
exit(0);
