<?php
// Use an isolated local MariaDB socket. All fixtures are connection-local.
if (PHP_SAPI !== 'cli' || empty($argv[1]) || substr($argv[1],0,1)!=='/') exit(1);
define('BASEPATH',realpath(__DIR__.'/../../system').'/');
define('APPPATH',dirname(__DIR__).'/');
define('ENVIRONMENT','testing');
function log_message(){}
function is_php($v){return version_compare(PHP_VERSION,$v,'>=');}
function config_item($k){return false;}
function show_error($e){throw new Exception($e);}
class CI_Model {public $db;}
require BASEPATH.'database/DB.php';
require APPPATH.'models/Recovery_review.php';
require APPPATH.'libraries/Recovery_import.php';
$db=DB(array('hostname'=>$argv[1],'username'=>getenv('USER'),'password'=>'','database'=>'fee_test','dbdriver'=>'mysqli','pconnect'=>false,'db_debug'=>false,'char_set'=>'utf8','dbcollat'=>'utf8_general_ci'),true);
function verify($ok,$label) {if(!$ok) throw new Exception($label);}
foreach(array('accounts(id int,account_name varchar(50),type int)','students(student_id int,first_name text,last_name text,roll_no text)',
'payments(id int PRIMARY KEY,student_id int,merged_challan text,statement_id int,paid int,fee_pay_through text,paid_date date,tid_no text,actual_amount decimal(18,2),bank_details text,challan_no int)',
'statement_upload_record(id int PRIMARY KEY AUTO_INCREMENT,account_id int,file text,date date,add_by text)',
'bank_reconciliation_statement(id int PRIMARY KEY AUTO_INCREMENT,trans_date date,credit decimal(18,2),debit text,balance text,description text,reference_no text,account_id int,statement_no int,tagged_amount varchar(80),created_at datetime)') as $schema) verify($db->query('CREATE TEMPORARY TABLE '.$schema.' ENGINE=InnoDB'),'schema');
verify($db->query(str_replace('CREATE TABLE','CREATE TEMPORARY TABLE',file_get_contents(APPPATH.'migrations/20261225_recovery_events.sql'))),'audit');
$db->query("INSERT INTO accounts VALUES(1,'Demo',1)");
$db->query("INSERT INTO students VALUES(1,'Demo','Student','TEST')");
$db->query("INSERT INTO payments VALUES(1,1,'A',NULL,1,'bank','2026-12-01','ABC123 ',400,'Demo',101),(2,1,'A',NULL,1,'bank','2026-12-01','ABC123 ',400,'Demo',102),(3,1,NULL,NULL,1,'bank','2026-12-01','ABC123',600,'Demo',103)");
$review=new Recovery_review();
$review->db=$db;
$import=new Recovery_import();
$user=array('user_id'=>1,'first_name'=>'QA','last_name'=>'Admin');
$line=array('01-12-2026','TID ABC123','1,000.00','ABC123');
$rows=$import->parse(array(array('Date','Description','Credit','TID'),$line,$line));
$preview=$import->run($db,$review,1,$rows,$user,'');
verify($preview['count']===1 && $preview['duplicates']===1,'preview');
$import->run($db,$review,1,$rows,$user,$preview['digest']);
verify($import->run($db,$review,1,$rows,$user,'')['count']===0,'duplicate import');
$cmd=array('statement'=>1,'action'=>'Link','receipt'=>1,'reason'=>'Test');
$review->change($cmd,$user);
$failed=false;
try {$review->change($cmd,$user);}catch(Exception $e){$failed=true;}
verify($failed,'reject duplicate');
$r=$review->review('2026-12-01','2026-12-31','');
verify($r['credits'][0]['remaining']==600 && count($r['pending'])===1,'partial');
$review->change(array_merge($cmd,array('receipt'=>3)),$user);
verify(!$review->review('2026-12-01','2026-12-31','')['credits'],'fully tagged');
$review->change(array_merge($cmd,array('action'=>'Unlink','event'=>$r['undo'][0])),$user);
verify($db->query('SELECT SUM(paid) AS n FROM payments')->row()->n==3,'all remain paid');
verify($review->review('2026-12-01','2026-12-31','')['credits'][0]['remaining']==400,'undo');
echo "Recovery import and review passed\n";
