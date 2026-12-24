<?php
define('BASEPATH',__DIR__);
class CI_Controller { public $db,$input,$load,$upload; }
class RR {private $r;function __construct($r){$this->r=$r;}function row_array(){return $this->r ? (array)$this->r : null;}function row(){return $this->r ? (object)$this->r : null;}function result_array(){return $this->r===null?array():array((array)$this->r);}}
class II {public $data=array();function post($key){return isset($this->data[$key])?$this->data[$key]:null;}}
class U {function initialize($c){}function set_allowed_types($s){}function do_upload($s){return false;}}
class L {function helper($h){}function library($l,$c=null){}}
class DB {
 public $requests=array(),$expenses=array(),$courseCampuses='1, 12'; private $fields=array(),$where=array(),$table='';
 function get_where($table,$where){
  if($table==='courses')return new RR(isset($where['course_id'])&&(int)$where['course_id']===7?array('course_id'=>7,'campus_ids'=>$this->courseCampuses):null);
  if($table==='expense_request'){if(is_array($where))$id=(int)$where['id'];else {preg_match('/\d+/',$where,$m);$id=(int)$m[0];}return new RR(isset($this->requests[$id])?$this->requests[$id]:null);}
  if($table==='petty_cash_college_wise')return new RR(array('id'=>1));
  if($table==='users')return new RR(array('device_id'=>null,'status'=>'1'));
  if($table==='expenses'){preg_match('/\d+/',$where,$m);foreach($this->expenses as $e)if($e['request_id']===(int)$m[0])return new RR($e);return new RR(null);}
  throw new Exception('Unexpected lookup '.$table);
 }
 function set($k,$v){$this->fields[$k]=$v;return $this;}
 function insert_id(){return count($this->requests);}
 function insert($table){$row=$this->fields;$this->fields=array();if($table==='expense_request'){$row['id']=count($this->requests)+1;$this->requests[$row['id']]=$row;}elseif($table==='expenses'){$this->expenses[]=$row;}else throw new Exception('Unexpected insert '.$table);return true;}
 function select($s){return $this;}function where($k,$v=null){$this->where=array($k=>$v);return $this;}function get($t){return new class {function result_array(){return array();}};}
 function update($t){$id=(int)reset($this->where);$this->requests[$id]=array_merge($this->requests[$id],$this->fields);$this->fields=array();return true;}
}
function pettycash_statement($id){return 10000;}
require __DIR__ . '/../controllers/AdminApi.php';
$ref=new ReflectionClass('AdminApi');$api=$ref->newInstanceWithoutConstructor();$api->db=new DB();$api->input=new II();$api->load=new L();$api->upload=new U();
function invoke($api,$method,$data){$api->input->data=$data;ob_start();$api->$method();$body=ob_get_clean();return json_decode($body,true);}
$base=array('user_id'=>3,'title'=>'Test','description'=>'test','expense_category_id'=>10,'campus_id'=>1,'amount'=>100);
$r=invoke($api,'insert_expense_request',$base+array('course_id'=>7));if($r['response_code']!=='1'||$api->db->requests[1]['course_id']!==7)throw new Exception('request course not saved');
$r=invoke($api,'insert_expense_request',array_merge($base,array('course_id'=>7,'campus_id'=>2)));if($r['response_code']!=='0'||count($api->db->requests)!==1)throw new Exception('invalid request accepted');
$r=invoke($api,'post_expense',array('expense_id'=>1,'course_id'=>7));if($r['response_code']!=='1'||($api->db->expenses[0]['course_id']!==7 || isset($api->db->expenses[0]['paid_type'])))throw new Exception('post course not carried');
$r=invoke($api,'post_expense',array('expense_id'=>1,'course_id'=>7));if($r['response_code']!=='1'||count($api->db->expenses)!==1)throw new Exception('duplicate post handling failed');
$r=invoke($api,'insert_expense_request',$base);if($r['response_code']!=='1'||isset($api->db->requests[2]['course_id']))throw new Exception('old mobile request incompatible');
$r=invoke($api,'post_expense',array('expense_id'=>2,'course_id'=>7));if($r['response_code']!=='1'||$api->db->expenses[1]['course_id']!==7||$api->db->requests[2]['course_id']!==7)throw new Exception('legacy request not tagged on posting');
$r=invoke($api,'insert_expense_request',$base+array('course_id'=>7));$r=invoke($api,'post_expense',array('expense_id'=>3,'course_id'=>8));if($r['response_code']!=='0'||count($api->db->expenses)!==2)throw new Exception('course overwrite accepted');
$approval=array('id'=>3,'approve_first'=>'approved','approve_second'=>'approved','approve_first_by'=>1,'approve_second_by'=>2,'first_comment'=>'','second_comment'=>'');
$r=invoke($api,'update_expense_approval',$approval);if($r['response_code']!=='1'||$api->db->requests[3]['course_id']!==7)throw new Exception('approval did not preserve course');
$edit=array('expense_id'=>3,'campus_id'=>12,'expense_category_id'=>10,'title'=>'Edited','description'=>'test','amount'=>100,'course_id'=>7);
$r=invoke($api,'update_expense_request',$edit);if($r['response_code']!=='1'||(int)$api->db->requests[3]['campus_id']!==12)throw new Exception('valid course edit failed');
$edit['campus_id']=2;$r=invoke($api,'update_expense_request',$edit);if($r['response_code']!=='0'||(int)$api->db->requests[3]['campus_id']!==12)throw new Exception('invalid course edit accepted');
$r=invoke($api,'insert_expense_request',$base);$r=invoke($api,'post_expense',array('expense_id'=>4));if($r['response_code']!=='1'||isset($api->db->expenses[2]['course_id']))throw new Exception('old mobile posting incompatible');
$r=invoke($api,'post_expense',array('expense_id'=>4,'course_id'=>7));if($r['response_code']!=='0'||count($api->db->expenses)!==3||isset($api->db->expenses[2]['course_id']))throw new Exception('duplicate old expense falsely tagged');
$r=invoke($api,'post_expense',array('expense_id'=>999,'course_id'=>7));if($r['response_code']!=='0'||count($api->db->expenses)!==3)throw new Exception('missing request accepted');
echo "PASS: new, approved, edited, invalid, legacy, duplicate and mismatched-course flows\n";
