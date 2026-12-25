<?php
// Use an isolated local MariaDB socket. Fixtures use a disposable schema shared by local CLI workers.
if (PHP_SAPI !== 'cli' || empty($argv[1]) || substr($argv[1],0,1)!=='/') exit(1);
define('BASEPATH',realpath(__DIR__.'/../../system').'/');
define('APPPATH',dirname(__DIR__).'/');
define('ENVIRONMENT','testing');
mysqli_report(MYSQLI_REPORT_OFF);
function log_message(){}
function is_php($v){return version_compare(PHP_VERSION,$v,'>=');}
function config_item($k){return false;}
function show_error($e){throw new Exception($e);}
class CI_Model {public $db;}
require BASEPATH.'database/DB.php';
require APPPATH.'helpers/payment_validation_helper.php';
require APPPATH.'libraries/Bank_fee_match.php';
require APPPATH.'models/Student.php';
class CI_Controller {public $db,$input,$load,$student,$session,$upload;}
require APPPATH.'controllers/Studentsapi.php';
require APPPATH.'controllers/Students.php';
class TestStudents extends Students {
    public function feeSmsAlertToStudent($student_id,$paid_date,$actual_amount){}
    public function feeSmsAlertToControlCenter($student_id,$paid_date,$actual_amount,$type,$add_by){}
    public function getChallanNo(){return 9999;}
}
class Stub {
    public $data,$error;
    function post($key=null){return $key===null?$this->data:(isset($this->data[$key])?$this->data[$key]:null);}
    function set_flashdata($k,$v){if ($k==='error') $this->error=$v;}
    function __call($k,$args){return false;}
}
function redirect($path){global $app; exit(json_encode(array('success'=>!$app->session->error,'message'=>$app->session->error)));}
function check($ok,$msg){if (!$ok) throw new Exception($msg);}
function sql($s){global $db;$q=$db->query($s);check($q,$s.json_encode($db->error()));return $q;}
$schema=isset($argv[2])?$argv[2]:'bank_test_'.bin2hex(random_bytes(6));
check(preg_match('/^bank_test_[0-9a-f]{12}$/D',$schema),'test schema');
$db=DB(array('hostname'=>$argv[1],'username'=>getenv('USER'),'password'=>'','database'=>'fee_test','dbdriver'=>'mysqli','pconnect'=>false,'db_debug'=>false,'char_set'=>'utf8','dbcollat'=>'utf8_general_ci'),true);
if (isset($argv[2])) {
    sql("USE $schema");
    $legacy=$argv[3]==='legacy';
    $ref=new ReflectionClass($legacy?'TestStudents':'Studentsapi');
    $app=$ref->newInstanceWithoutConstructor();
    $app->load=$app->session=$app->input=$app->upload=new Stub();
    $app->input->data=json_decode($argv[4],true);
    $app->student=new Student();
    $app->db=$app->student->db=$db;
    if ($legacy) $app->paid_payment_action(1);
    $user=$ref->getProperty('current_user');
    $user->setAccessible(true);
    $user->setValue($app,array('role'=>'Admin','first_name'=>'Test','last_name'=>'User'));
    if ($argv[3]==='verify') $app->payments_verify_fee();
    if ($argv[3]==='edit') $app->payments_edit_update(1,2);
    $app->payments_pay(1);
}
function startRequest($fields=array(),$mode='submit'){
    global $argv,$schema;
    $body=$fields+array('fee_pay_through'=>'bank','fee_ids'=>'1,2,3,4,5','tid_no'=>" TEST530190995511 \n",'bank_details'=>'Demo','paid_date'=>'2026-12-15','actual_amount'=>'21000','challans'=>'1,2,3,4,5');
    $cmd=array(PHP_BINARY,__FILE__,$argv[1],$schema,$mode,json_encode($body));
    return popen(implode(' ',array_map('escapeshellarg',$cmd)),'r');
}
function result($p){
    $s=stream_get_contents($p);
    check(pclose($p)===0 && isset(json_decode($s,true)['success']),'API response '.$s);
    return json_decode($s,true)['success'];
}
function state(){
    return sql('SELECT SUM(paid),COUNT(statement_id),COUNT(DISTINCT merged_challan),COUNT(DISTINCT tid_no) FROM payments')->row_array()
        +sql('SELECT SUM(CAST(tagged_amount AS DECIMAL(18,2))) tags FROM bank_reconciliation_statement')->row_array();
}
function reject($fields,$mode='submit'){
    $before=state();
    check(!result(startRequest($fields,$mode)) && state()===$before,'must reject without mutation '.json_encode($fields));
}
sql("CREATE DATABASE $schema");
try {
    sql("USE $schema");
    sql('CREATE TABLE update_payment_requests(id int,ok_by_admin int) ENGINE=InnoDB');
    sql('CREATE TABLE accounts(id int PRIMARY KEY,account_name text,type int) ENGINE=InnoDB');
    sql('CREATE TABLE students(student_id int,first_name text,last_name text,roll_no text) ENGINE=InnoDB');
    sql('CREATE TABLE payments(id int PRIMARY KEY,student_id int,paid int DEFAULT 0,amount int,statement_id int,
        merged_challan text,paid_challans text,actual_amount decimal(18,2),challan_no int,paid_date date,actual_paid_date date,
        payment_plan text,dead_line date,fee_pay_through text,bank_details text,tid_no text,scan_challan text,fine_application text,
        discount text,college_fee text,last_edit text,paid_by text,fine_amount text,shifted_installment text,removed_previous_fine text,
        shifted_previous_fine text,removed_fine text,submitted_fee_campus_id text,shifted_fine text,closing_id int,fee_submit_type text,clear_by text,clear_college_fee int, contract_id int DEFAULT 0) ENGINE=InnoDB');
    sql('CREATE TABLE bank_reconciliation_statement(id int PRIMARY KEY,account_id int,trans_date date,credit text,tagged_amount text,description text,reference_no text,expense_id int DEFAULT 0) ENGINE=InnoDB');
    sql("INSERT INTO accounts VALUES(1,'Demo',1),(2,'Other',1)");
    sql("INSERT INTO students VALUES(1,'Test','Student','1')");
    for ($i=1;$i<=12;$i++) sql("INSERT INTO payments(id,student_id,amount,challan_no) VALUES($i,1,4200,$i)");
    sql("INSERT INTO bank_reconciliation_statement VALUES(10,1,'2026-12-15','21,000.00','0','Deposit TEST530190995511\n','',0)");
    $verify=array('bank'=>'Demo','tid'=>'TEST530190995511 ','amount'=>21000);
    check(result(startRequest($verify,'verify')),'verify');
    foreach (array(array('tid_no'=>''),array('tid_no'=>'0995511'),array('tid_no'=>'%'),array('bank_details'=>'Other'),
        array('paid_date'=>'2026-12-16'),array('statement_id'=>99),array('actual_amount'=>21000.01),
        array('actual_amount'=>20999),array('prev_fine_status'=>'shift')) as $bad) reject($bad);
    reject(array('tid_no'=>'bad'),'legacy');
    sql("INSERT INTO bank_reconciliation_statement SELECT 11,account_id,trans_date,credit,tagged_amount,description,reference_no,0 FROM bank_reconciliation_statement");
    reject(array());
    sql('DELETE FROM bank_reconciliation_statement WHERE id=11');
    sql("UPDATE payments SET paid=1,bank_details='Demo',paid_date='2026-12-15',fee_pay_through='bank',tid_no='TEST530190995511 ' WHERE id=12");
    reject(array());
    sql("UPDATE payments SET paid=0,tid_no=NULL WHERE id=12");
    sql("CREATE TRIGGER fail_second BEFORE UPDATE ON payments FOR EACH ROW BEGIN IF NEW.id=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test'; END IF; END");
    reject(array());
    sql("DROP TRIGGER fail_second");
    check(result(startRequest(array('statement_id'=>10))),'merged success');
    check(array_values(state())==array(5,1,1,1,21000),'one tag for five');
    check(sql("SELECT id FROM payments WHERE BINARY tid_no='TEST530190995511' AND paid=1")->num_rows()===5,'normalized');
    reject(array('fee_ids'=>'6'));
    reject($verify,'verify');
    sql("INSERT INTO bank_reconciliation_statement VALUES(12,1,'2026-12-15','8400','0','','REF1',0)");
    $partial=array('fee_ids'=>'6','tid_no'=>'REF1','actual_amount'=>4200);
    check(result(startRequest($partial,'legacy')),'legacy reference');
    reject($partial);
    $a=startRequest(array('fee_ids'=>'7')+$partial);
    $b=startRequest(array('fee_ids'=>'8')+$partial);
    check((int)result($a)+(int)result($b)===1,'concurrent credit');
    check(state()['tags']==29400,'no overtag');
    check(result(startRequest(array('fee_ids'=>'9','fee_pay_through'=>'college','actual_amount'=>4200))),'cash');
    check(state()['tags']==29400,'cash leaves tags alone');
    $edit=array('reason'=>'test','action'=>'payment_method','tid_no'=>'NEW1 ');
    reject($edit,'edit');
    reject(array('action'=>'paid_date','paid_date'=>'2026-12-16')+$edit,'edit');
    sql("INSERT INTO bank_reconciliation_statement VALUES(13,1,'2026-12-15','21000','0','','NEW1',0)");
    reject(array('statement_id'=>12)+$edit,'edit');
    check(result(startRequest($edit,'edit')),'move merged receipt');
    check(sql('SELECT id FROM payments WHERE statement_id=13')->num_rows()===1,'one moved link');
    check(sql("SELECT id FROM payments WHERE tid_no='NEW1'")->num_rows()===5,'all TIDs moved');
    check(state()['tags']==29400 && sql('SELECT tagged_amount FROM bank_reconciliation_statement WHERE id=10')->row()->tagged_amount==0,'old tag released once');
    sql("INSERT INTO bank_reconciliation_statement VALUES(14,1,'2026-12-15','8400.50','0','','LAST',0)");
    $same=array('fee_ids'=>'10','tid_no'=>'LAST','actual_amount'=>'4200.25');
    $a=startRequest($same);
    $b=startRequest($same);
    check((int)result($a)+(int)result($b)===1,'same fee cannot consume credit twice');
    check(state()['tags']==33600.25,'fractional credit');
    sql("UPDATE bank_reconciliation_statement SET expense_id=5 WHERE id=14");
    reject(array('fee_ids'=>'11')+$same);
    echo "Bank fee tests passed\n";
} finally {sql("DROP DATABASE $schema");}
