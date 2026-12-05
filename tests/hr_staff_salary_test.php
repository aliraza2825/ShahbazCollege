<?php
// Exercise the real staff_save method with an isolated fake database.
$source = file_get_contents(__DIR__ . '/../controllers/Hrapi.php');
$start = strpos($source, "\tpublic function staff_save(");
$end = strpos($source, "\n\tpublic function staff_delete(", $start);
if ($start === false || $end === false) throw new Exception('staff_save not found');
class StaffResponse extends Exception { public $data; public $status; function __construct($data, $status) { $this->data=$data; $this->status=$status; } }
class StaffDb {
    public $rows = array(array('id'=>1,'percent'=>32), array('id'=>2,'percent'=>10));
    public $selected = null; public $fields = array(); public $writes = array();
    function where_in($key,$ids) { $this->selected=$ids; return $this; }
    function get($table) { $rows=$this->rows; if ($this->selected !== null) { $ids=$this->selected; $rows=array_values(array_filter($rows,function($r) use ($ids) { return in_array($r['id'],$ids); })); $this->selected=null; } return new StaffResult($rows); }
    function get_where($table,$where) { return new StaffResult(array(array('user_id'=>123, 'role'=>'Teacher'))); }
    function set($key,$val) { $this->fields[$key]=$val; return $this; }
    function where($key,$val) { return $this; }
    function update($table) { $this->writes[]=array('update',$table,$this->fields); }
    function delete($table) { $this->writes[]=array('delete',$table); }
    function insert($table,$row) { $this->writes[]=array('insert',$table,$row); }
}
class StaffResult { private $data; function __construct($d) { $this->data=$d; } function row_array() { return isset($this->data[0]) ? $this->data[0] : array(); } function result_array() { return $this->data; } }
eval('class StaffHarness { public $db; public $body; public $current_user=array("user_id"=>1); function _body() { return $this->body; } function _is_admin() { return true; } function _json($data,$status=200) { throw new StaffResponse($data,$status); }' . substr($source,$start,$end-$start) . '}');
function verify($ok,$label) { if (!$ok) throw new Exception($label); echo "PASS: $label\n"; }
function run_staff_case($gross,$salary,$ids) { $h=new StaffHarness; $h->db=new StaffDb; $h->body=array('gross_salary'=>$gross,'salary'=>$salary,'allowance_ids'=>$ids); try { $h->staff_save(123); } catch (StaffResponse $r) { return array($h->db,$r); } throw new Exception('No response'); }
list($db,$r)=run_staff_case('55000','999',[1]);
verify($r->status===200 && $db->fields['gross_salary']==='55000' && $db->fields['salary']===37400.0,'32% allowance saves gross 55000 and salary 37400');
verify($db->writes[2][2]['amount']===17600.0,'allowance amount remains 32% of gross');
list($db,$r)=run_staff_case('15000','999',[1]);
verify($db->fields['salary']===10200.0,'15000 produces 10200');
list($db,$r)=run_staff_case('32085','999',[1]);
verify($db->fields['salary']===21817.8,'fractional salary is calculated to two decimals');
list($db,$r)=run_staff_case('55000','23000',[]);
verify($db->fields['salary']==='23000','unselected allowance preserves existing salary behavior');
list($db,$r)=run_staff_case('55000','23000',[2]);
verify($db->fields['salary']==='23000','other allowance percentages remain unchanged');
list($db,$r)=run_staff_case('','23000',[1]);
verify($r->status===422 && !$db->writes,'invalid gross is rejected before any writes');
