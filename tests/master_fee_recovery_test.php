<?php
// CLI only. Pass a disposable local MariaDB socket with a blank test database.
if (PHP_SAPI !== 'cli' || empty($argv[1]) || substr($argv[1],0,1)!=='/') exit(1);
define('BASEPATH', __DIR__);
class CI_Model { public $db; }
require __DIR__.'/../models/Master_fee_recovery.php';
class RecoveryDB extends PDO {
    public function queryRows($sql,$args) {
        $stmt=$this->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
class RecoveryFixture {
    public $db, $rows;
    public $optional=false;
    function table_exists($name) {return $this->optional || !in_array($name,array('master_recovery_events','expenses'));}
    function field_exists($field,$table) {return $this->optional && $field==='bank_statement_id' && $table==='expenses';}
    function query($sql,$args=array()) {$this->rows=$this->db->queryRows($sql,$args);return $this;}
    function result_array(){return $this->rows;}
}
$model=new Master_fee_recovery();
$model->db=new RecoveryFixture();
$db=$model->db->db=new RecoveryDB('mysql:unix_socket='.$argv[1].';dbname=fee_test',getenv('USER'),'',
    array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_STRINGIFY_FETCHES=>true));
foreach(array(
    'closing_perday(campus_id int,campus_closing_id varchar(30),close_type int,checked_by text,closed_by text,for_year int,for_month int,for_day int,closed_amount int)',
    'payments(id int,closing_id varchar(30),student_id int,paid int,actual_amount decimal(18,2),paid_date date,actual_paid_date date,submitted_fee_campus_id int,statement_id int,settlement_payment_id int,fee_pay_through text,bank_details text,tid_no text,receipt_no text,paid_by text,challan_no int,payment_comment text,merged_challan text)',
    'students(student_id int,first_name text,last_name text,roll_no text,course_id int,class_id int)',
    'campuses(campus_id int,campus_name text)','classes(class_id int,name text,session text,campus_id int)',
    'courses(course_id int,course_name text)','accounts(id int,type int,account_name text)',
    'bank_reconciliation_statement(id int,trans_date date,account_id int,credit decimal(18,2),closing_id int,bank_transfer_id int,paypro_id int)',
    'paypro_bank_channel_tags(bank_trans_id int,settlement_id int,paid_via text)',
    'settlement_payments(id int,settlement_id int,paid_via text)'
) as $schema) $db->exec('CREATE TEMPORARY TABLE '.$schema);
$db->exec("INSERT INTO students VALUES (1,'Test','Student','AA',1,2);
INSERT INTO classes VALUES(2,'Year 1','2026',9);
INSERT INTO campuses VALUES(3,'Paid here'),(9,'Enrolled here');
INSERT INTO accounts VALUES(5,1,'Demo');
INSERT INTO bank_reconciliation_statement VALUES(10,'2026-12-10',5,12000,0,0,0),(11,'2026-12-15',5,800,0,0,77);
INSERT INTO paypro_bank_channel_tags VALUES(11,77,'MBL');
INSERT INTO settlement_payments VALUES(8,77,'MBL');
INSERT INTO payments(id,student_id,paid,actual_amount,paid_date,submitted_fee_campus_id,statement_id,fee_pay_through,challan_no,payment_comment,merged_challan,settlement_payment_id) VALUES
(1,1,1,4000,'2026-12-11',3,10,'bank',101,'Council','100',NULL),
(2,1,1,4000,'2026-12-11',3,NULL,'bank',102,'Extra','100',NULL),
(3,1,1,500.25,'2026-12-01',3,NULL,'college',103,'College',NULL,NULL),
(4,1,0,500,'2026-12-01',3,NULL,'college',104,'Unpaid',NULL,NULL),
(5,1,1,500,'2026-11-30',3,NULL,'college',105,'Early',NULL,NULL),
(6,1,1,810,'2026-12-12',3,NULL,'pay_pro',106,'Fee',NULL,8),
(7,1,1,300,'2026-12-12',3,NULL,'bank',107,'Exception',NULL,NULL),
(8,1,1,250,'2026-12-12',NULL,NULL,'hbl',108,'Fine',NULL,NULL)");
$db->exec("ALTER TABLE bank_reconciliation_statement ADD tagged_amount int, ADD cash_deposit_id int, ADD payment_id int, ADD statement_id int, ADD expense_id int, ADD reference_no text, ADD description text, ADD statement_no int, ADD related_to int, ADD salary_expense_ids text, ADD profit_distribution_id int, ADD loan_id int, ADD is_council_fee int, ADD reversal_payroll_id int, ADD reversal_payroll_trans_id int, ADD reversal_payroll_expense_id int");
function checkRecovery($q,$expected,$campuses=null,$accounts=null) {
    global $model;
    $result=$model->report($q+array('from'=>'2026-12-01','to'=>'2026-12-31'),$campuses,$accounts);
    if(array_sum(array_column($result['rows'],'amount'))!=$expected) throw new Exception(json_encode($result));
    return $result;
}
$all=checkRecovery(array(),5860.25);
checkRecovery(array('detail'=>1),5560.25);
checkRecovery(array('detail'=>1,'exceptions'=>1),300);
checkRecovery(array('detail'=>1,'search'=>'102','to'=>'2026-12-10'),4000);
checkRecovery(array('detail'=>1,'account_id'=>5),4810);
checkRecovery(array('detail'=>1),5310.25,array(3),array(5));
checkRecovery(array('detail'=>1),0,array(9),array(5));
checkRecovery(array('detail'=>1),500.25,array(3),array());
checkRecovery(array('detail'=>1,'tag_status'=>'Awaiting link'),250);
try { checkRecovery(array('from'=>'2026-11-30'),0); throw new Exception('cutoff'); } catch(InvalidArgumentException $ok){}
$db->exec("UPDATE payments SET bank_details='Demo',tid_no=' 765432 ' WHERE id=7;
INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,description) VALUES(44,5,'2026-12-12',300,'TID 765432 payment')");
checkRecovery(array('detail'=>1,'tag_status'=>'Awaiting link'),550);
$db->exec("INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,description) VALUES(45,5,'2026-12-12',300,'TID 765432 payment')");
checkRecovery(array('detail'=>1,'exceptions'=>1),300);
// A closing can include non-fee cash. Count just the merged fee once, on receipt day.
$db->exec("INSERT INTO closing_perday VALUES
(3,'C01',2,'1','Cashier',2026,12,3,9000),(9,'C01',1,NULL,'Other',2026,12,3,6000),
(3,'C02',2,'0','Cashier',2026,12,4,100),(3,'C03',1,'1','Cashier',2026,12,4,120),
(3,'C04',3,NULL,'Cashier',2026,12,4,130);
INSERT INTO payments(id,student_id,paid,actual_amount,paid_date,actual_paid_date,submitted_fee_campus_id,fee_pay_through,merged_challan,closing_id) VALUES
(9,1,1,6000,'2026-11-30','2026-12-02',3,'college','M1','0'),
(10,1,1,6000,'2026-11-30','2026-12-02',3,'college','M1','C01'),
(11,1,1,100,'2026-12-04','2026-12-04',3,'cash',NULL,'C02'),
(12,1,1,120,'2026-12-04','2026-12-04',3,'college',NULL,'C03'),
(13,1,1,130,'2026-12-04','2026-12-04',3,'college',NULL,'C04'),
(14,1,1,500,'2026-12-04','2026-12-04',3,'college',NULL,'missing');
INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,closing_id) VALUES(46,5,'2026-12-05',9000,1)");
checkRecovery(array('mode'=>'Cash'),7350.25);
checkRecovery(array('detail'=>1),12410.25);
checkRecovery(array('bank_only'=>1,'detail'=>1),5060);
checkRecovery(array('cash_status'=>'Cash in hand'),0,array(9));
checkRecovery(array('account_id'=>5,'mode'=>'Cash'),0);
foreach(array('Cash in hand'=>6000,'Cash pending verification'=>100,'Not closed'=>500.25,'Bank closing'=>120,'PayPro closing'=>130,'Check closing'=>500) as $status=>$value) {
    checkRecovery(array('cash_status'=>$status),$value);
    checkRecovery(array('cash_status'=>$status,'detail'=>1),$value);
}
$row=checkRecovery(array('from'=>'2026-12-02','to'=>'2026-12-02','detail'=>1),6000,array(3),array())['rows'][0];
if ($row['closing_ref']!=='C01' || $row['closing_date']!=='2026-12-03' || $row['closed_by']!=='Cashier') throw new Exception('Closing details');
$db->exec("INSERT INTO closing_perday SELECT * FROM closing_perday WHERE campus_id=3 AND campus_closing_id='C01'");
checkRecovery(array('cash_status'=>'Check closing'),6500);
checkRecovery(array('mode'=>'Cash'),7350.25);
$pending=checkRecovery(array('tag_status'=>'Pending','detail'=>1),600);
if (count($pending['rows'])!==2) throw new Exception('Pending statement details');
checkRecovery(array('tag_status'=>'Pending','detail'=>1,'search'=>'765432'),600);
checkRecovery(array('tag_status'=>'Pending','detail'=>1,'to'=>'2026-12-11'),0);
checkRecovery(array('tag_status'=>'Pending','detail'=>1),0,null,array());
$summary=checkRecovery(array('detail'=>0),12710.25);
if (array_sum(array_column($summary['pending_rows'],'amount'))!=600) throw new Exception('Pending statement totals');
$model->db->optional=true;
$db->exec("CREATE TEMPORARY TABLE expenses(bank_statement_id int);
CREATE TEMPORARY TABLE master_recovery_events(id int,statement_id int,receipt_id int,action_name text);
ALTER TABLE bank_reconciliation_statement MODIFY tagged_amount varchar(30), MODIFY credit varchar(30);
INSERT INTO accounts VALUES(6,1,'Second'),(7,2,'Petty cash');
INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,tagged_amount,reference_no,description) VALUES
(50,6,'2026-12-14','2,100.25','0.00','ABC','Demo credit'),
(51,6,'2026-12-14','300','0.01','Part','Partial'),
(52,6,'2026-12-14','0',NULL,NULL,'Debit'),
(53,6,'2026-12-14','200',NULL,NULL,'Linked expense'),
(54,6,'2026-12-14','200',NULL,NULL,'Linked PayPro'),
(55,6,'2026-12-14','200',NULL,NULL,'Transfer'),
(56,6,'2026-12-14','200',NULL,NULL,'Reviewed'),
(57,6,'2026-12-14','400','',NULL,'Reset'),
(58,6,'2026-12-15','100',NULL,NULL,'Another day'),
(59,7,'2026-12-14','300',NULL,NULL,'Non-bank');
INSERT INTO expenses VALUES(53);
INSERT INTO paypro_bank_channel_tags VALUES(54,1,'Test');
INSERT INTO bank_reconciliation_statement(id,bank_transfer_id) VALUES(60,55);
INSERT INTO master_recovery_events VALUES(1,56,0,'Non-fee'),(2,57,0,'Transfer'),(3,57,0,'Unknown'),(4,50,0,'Import')");
foreach(array('closing_id','cash_deposit_id','bank_transfer_id','expense_id','statement_id','related_to',
    'paypro_id','payment_id','salary_expense_ids','profit_distribution_id','loan_id','is_council_fee',
    'reversal_payroll_id','reversal_payroll_trans_id','reversal_payroll_expense_id') as $i=>$field) {
    $id=100+$i;
    $db->exec("INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,$field) VALUES($id,6,'2026-12-14','100',800)");
}
$day=array('account_id'=>6,'from'=>'2026-12-14','to'=>'2026-12-14','tag_status'=>'Pending');
$daily=checkRecovery($day,0,null,array(6))['pending_rows'];
if (count($daily)!==1 || $daily[0]['entries']!=2 || $daily[0]['amount']!=2500.25) throw new Exception('Daily credits');
checkRecovery($day+array('detail'=>1),2500.25);
checkRecovery($day+array('detail'=>1,'search'=>'ABC'),2100.25);
checkRecovery($day+array('detail'=>1),0,null,array(5));
checkRecovery(array('detail'=>1,'tag_status'=>'Pending'),3200.25);
checkRecovery(array('detail'=>1,'tag_status'=>'Pending','account_id'=>6),2600.25);
checkRecovery(array('detail'=>1),12410.25);
echo "Recovery tests passed\n";
