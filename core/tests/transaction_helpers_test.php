<?php
// Pure checks, no database: skip the env validation in config.php (CI has no .env).
define('RAKI_SKIP_ENV_VALIDATION', true);
chdir(__DIR__ . '/../..');
$GLOBALS['TXN_BATCH'] = true;
require 'transaction/create-transaction.php';
$fail=0;
function t($n,$c){global $fail; echo ($c?'ok  ':'FAIL')." $n\n"; if(!$c)$fail++;}
function rej(callable $f){ try{$f();return null;}catch(TransactionReply $r){return $r->status.':'.$r->getMessage();} }
t('gps ok', txnParseGps('-6.2','106.8')===[-6.2,106.8]);
t('gps null', txnParseGps(null,null)===[null,null]);
t('gps one', str_contains(rej(fn()=>txnParseGps(1,null))??'','bersamaan'));
t('gps range', rej(fn()=>txnParseGps(91,1))==='422:Invalid latitude');
t('gps lng range', rej(fn()=>txnParseGps(1,181))==='422:Invalid longitude');
[$rows,$paid]=txnPreparePayments([['payment_method'=>'cash','amount'=>5000],['payment_method'=>'edc_flazz','amount'=>2500,'reference_no'=>' A1 ']]);
t('pay total', $paid===7500 && $rows[1]['reference_no']==='A1' && $rows[0]['reference_no']===null);
t('pay bad method', str_contains(rej(fn()=>txnPreparePayments([['payment_method'=>'x','amount'=>1]]))??'','payment_method'));
t('pay bad amount', str_contains(rej(fn()=>txnPreparePayments([['payment_method'=>'cash','amount'=>0]]))??'','amount'));
t('pay missing', str_contains(rej(fn()=>txnPreparePayments([['amount'=>1]]))??'','Invalid payment at index 0'));
$staff=(object)['role'=>'Outlet','username'=>'u','company_id'=>'c'];
t('date staff=today', substr(txnResolveSaleDate(['transaction_date'=>'2000-01-01'],null,$staff,null),0,10)===substr(getCurrentDateTimeJakarta(),0,10));
t('date offline', txnResolveSaleDate([],'2026-01-01 10:00:00',$staff,null)==='2026-01-01 10:00:00');
$now=strtotime('2026-01-02T12:00:00+07:00');
$c=fn($sent,$at)=>txnOfflineClockCheck($sent,$at,$now);
t('clock ok', $c('2026-01-02T05:00:00.000Z','2026-01-02T04:00:00.000Z')===['flags'=>[],'clock_skew_seconds'=>0]);
t('clock behind', $c('2026-01-02T03:00:00Z','2026-01-02T02:00:00Z')===['flags'=>['device_clock'],'clock_skew_seconds'=>-7200]);
t('clock ahead', $c('2026-01-03T05:00:00Z','2026-01-02T04:00:00Z')['flags']===['device_clock']);
t('clock tolerance', $c('2026-01-02T05:05:00Z','2026-01-02T04:00:00Z')['flags']===[]);
t('late sync', $c('2026-01-02T05:00:00Z','2026-01-01T04:00:00Z')['flags']===['late_sync']);
t('old client', $c(null,'2026-01-02T04:00:00Z')===['flags'=>[],'clock_skew_seconds'=>null]);
t('bad sent_at', $c('x y z','2026-01-02T04:00:00Z')['clock_skew_seconds']===null);
echo $fail?"FAILED\n":"ALL OK\n"; exit($fail?1:0);
