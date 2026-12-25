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
    function table_exists($name) {return $name!=='master_recovery_events';}
    function query($sql,$args) {$this->rows=$this->db->queryRows($sql,$args);return $this;}
    function result_array(){return $this->rows;}
}
$model=new Master_fee_recovery();
$model->db=new RecoveryFixture();
$db=$model->db->db=new RecoveryDB('mysql:unix_socket='.$argv[1].';dbname=fee_test',getenv('USER'),'',
    array(PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_STRINGIFY_FETCHES=>true));
foreach(array(
    'payments(id int,student_id int,paid int,actual_amount decimal(18,2),paid_date date,actual_paid_date date,submitted_fee_campus_id int,statement_id int,settlement_payment_id int,fee_pay_through text,bank_details text,tid_no text,receipt_no text,paid_by text,challan_no int,payment_comment text,merged_challan text)',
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
$db->exec("ALTER TABLE bank_reconciliation_statement ADD tagged_amount int, ADD cash_deposit_id int, ADD payment_id int, ADD statement_id int, ADD expense_id int, ADD reference_no text, ADD description text");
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
checkRecovery(array('detail'=>1,'tag_status'=>'Pending'),250);
try { checkRecovery(array('from'=>'2026-11-30'),0); throw new Exception('cutoff'); } catch(InvalidArgumentException $ok){}
$db->exec("UPDATE payments SET bank_details='Demo',tid_no=' 765432 ' WHERE id=7;
INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,description) VALUES(44,5,'2026-12-12',300,'TID 765432 payment')");
checkRecovery(array('detail'=>1,'tag_status'=>'Pending'),550);
$db->exec("INSERT INTO bank_reconciliation_statement(id,account_id,trans_date,credit,description) VALUES(45,5,'2026-12-12',300,'TID 765432 payment')");
checkRecovery(array('detail'=>1,'exceptions'=>1),300);
echo "Recovery tests passed\n";
