<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Recovery_review extends CI_Model
{
    private function rows($sql,$args=array())
    {
        $result=$this->db->query($sql,$args);
        if (!$result) throw new Exception('Unable to read reconciliation data.');
        return $result->result_array();
    }

    public function coverage($accounts)
    {
        $where='';
        if ($accounts!==null) {
            $ids=array_filter(array_map('intval',$accounts));
            if (!$ids) return array();
            $where=' AND account_id IN ('.implode(',',$ids).')';
        }
        return $this->rows("SELECT account_id,MIN(trans_date) first_day,MAX(trans_date) last_day,MAX(created_at) imported
            FROM bank_reconciliation_statement WHERE trans_date>='2026-12-01' $where GROUP BY account_id");
    }

    private function available($b)
    {
        foreach (array('closing_id','cash_deposit_id','bank_transfer_id','expense_id','statement_id','related_to',
            'paypro_id','payment_id','salary_expense_ids','profit_distribution_id','loan_id','is_council_fee',
            'reversal_payroll_id','reversal_payroll_trans_id','reversal_payroll_expense_id') as $field)
            if (!empty($b[$field])) return false;
        return true;
    }

    public function review($from,$to,$account)
    {
        $args=array($from,$to);
        $accountSql='';
        if ($account!=='') {
            $accountSql=' AND b.account_id=?';
            $args[]=(int)$account;
        }
        $rows=$this->rows("SELECT b.* FROM bank_reconciliation_statement b
            WHERE b.trans_date BETWEEN ? AND ? AND REPLACE(b.credit,',','')+0>0 $accountSql
            ORDER BY b.trans_date DESC,b.id DESC",$args);
        $history=$this->rows("SELECT e.* FROM master_recovery_events e JOIN bank_reconciliation_statement b ON b.id=e.statement_id
            WHERE b.trans_date BETWEEN ? AND ? $accountSql ORDER BY e.id DESC",$args);
        $state=array();
        foreach ($history as $event) {
            if ($event['action_name']==='Import') continue;
            $key=$event['statement_id'].':'.$event['receipt_id'];
            if (!isset($state[$key])) $state[$key]=$event;
        }
        $links=array();
        $linked=$this->rows("SELECT p.statement_id, p.student_id, COALESCE(NULLIF(p.merged_challan,''),CONCAT('p',p.id)) receipt,
            MAX(p.actual_amount) amount FROM payments p JOIN bank_reconciliation_statement b ON b.id=p.statement_id
            WHERE b.trans_date BETWEEN ? AND ? $accountSql AND p.paid=1 GROUP BY p.statement_id,p.student_id,receipt",$args);
        foreach ($linked as $row) {
            $id=$row['statement_id'];
            if (!isset($links[$id])) $links[$id]=0;
            $links[$id]+=(float)$row['amount'];
        }
        $credits=array();
        foreach ($rows as $b) {
            if (!$this->available($b)) continue;
            $id=$b['id'];
            $credit=(float)str_replace(',','',$b['credit']);
            $used=(float)str_replace(',','',$b['tagged_amount']);
            $linkedAmount=isset($links[$id])?$links[$id]:0;
            $conflict=abs($used-$linkedAmount)>0.005 || $used>$credit;
            if (!$conflict && $credit<=$used) continue;
            $category=isset($state[$id.':0'])?$state[$id.':0']['action_name']:'Unknown';
            $credits[]=array('id'=>$id,'account_id'=>$b['account_id'],'date'=>$b['trans_date'],'reference'=>$b['reference_no'],
                'description'=>$b['description'],'credit'=>$credit,'tagged'=>$used,'remaining'=>round($credit-$used,2),
                'category'=>$conflict?'Check links':$category);
        }
        $pending=$this->rows("SELECT MIN(p.id) receipt_id,p.student_id,MAX(CONCAT_WS(' ',s.first_name,s.last_name)) student,
            MAX(s.roll_no) roll_no, MAX(TRIM(p.tid_no)) tid, GROUP_CONCAT(p.challan_no) challans,
            MAX(p.actual_amount) amount,MAX(p.paid_date) paid_date, MAX(a.id) account_id
            FROM payments p JOIN students s ON s.student_id=p.student_id
            JOIN accounts a ON a.account_name=p.bank_details AND a.type=1
            WHERE p.paid=1 AND p.fee_pay_through='bank' AND p.paid_date BETWEEN ? AND ?
            GROUP BY p.student_id,CASE WHEN COALESCE(p.merged_challan,'') IN ('','0') THEN CONCAT('p',p.id) ELSE CONCAT('m',p.merged_challan) END
            HAVING COALESCE(MAX(p.statement_id),0)=0 AND COUNT(DISTINCT a.id)=1",array($from,$to));
        $undo=array();
        foreach ($state as $item) if ($item['action_name']==='Link') $undo[]=$item['id'];
        return array('credits'=>$credits,'pending'=>$pending,'history'=>$history,'undo'=>$undo);
    }

    public function logEvent($b,$receipt,$action,$amount,$user,$reason)
    {
        if (!$this->db->insert('master_recovery_events',array('statement_id'=>$b,'receipt_id'=>$receipt,
            'action_name'=>$action,'amount'=>$amount,'actor_id'=>$user['user_id'],
            'actor_name'=>trim($user['first_name'].' '.$user['last_name']),'reason'=>$reason,
            'created_at'=>date('Y-m-d H:i:s')))) throw new Exception('Could not record the action.');
    }

    public function change($body,$user)
    {
        $body+=array('statement'=>0,'receipt'=>0,'action'=>'','reason'=>'','event'=>0);
        $id=(int)$body['statement'];
        $receipt=(int)$body['receipt'];
        $action=$body['action'];
        foreach ($body as $v) if (!is_scalar($v)) throw new Exception('Invalid action.');
        $reason=trim($body['reason']);
        if (!$id || !$reason || strlen($reason)>500) throw new Exception('Enter a reason (up to 500 bytes).');
        if (!$this->db->trans_begin()) throw new Exception('Transaction unavailable.');
        try {
            $rows=$this->rows("SELECT * FROM bank_reconciliation_statement WHERE id=? AND trans_date>='2026-12-01' FOR UPDATE",array($id));
            if (!$rows || !$this->available($rows[0])) throw new Exception('Credit is no longer available.');
            $b=$rows[0];
            $credit=round((float)str_replace(',','',$b['credit'])*100);
            $used=round((float)str_replace(',','',$b['tagged_amount'])*100);
            if ($credit<=0 || $used<0 || $credit<$used) throw new Exception('Check the bank amount.');
            $linked=$this->rows("SELECT MAX(actual_amount) amount FROM payments WHERE statement_id=? AND paid=1 GROUP BY student_id,COALESCE(NULLIF(merged_challan,''),CONCAT('p',id))",array($id));
            if (round(array_sum(array_column($linked,'amount'))*100)!=$used) throw new Exception('Check existing links first.');
            $amount=$credit-$used;
            if (in_array($action,array('Unknown','Fee','Non-fee','Transfer','Cash deposit'),true)) {
                if ($amount<=0) throw new Exception('Already allocated.');
                $receipt=0;
            } elseif ($action==='Link' || $action==='Unlink') {
                $first=$this->rows('SELECT * FROM payments WHERE id=? FOR UPDATE',array($receipt));
                if (!$first) throw new Exception('Receipt missing.');
                $p=$first[0];
                $group=empty($p['merged_challan'])?$first:$this->rows('SELECT * FROM payments WHERE student_id=? AND merged_challan=? AND paid=1 ORDER BY id FOR UPDATE',array($p['student_id'],$p['merged_challan']));
                if (!$group || (int)$group[0]['id']!==$receipt) throw new Exception('Refresh the receipt.');
                $accounts=$this->rows('SELECT id FROM accounts WHERE account_name=? AND type=1',array($p['bank_details']));
                if (count($accounts)!==1 || $accounts[0]['id']!=$b['account_id']) throw new Exception('Different bank account.');
                $amount=round((float)$p['actual_amount']*100);
                foreach ($group as $child) {
                    if (!$child['paid'] || strtolower($child['fee_pay_through'])!=='bank' || $child['paid_date']!==$b['trans_date']
                        || $child['bank_details']!==$p['bank_details'] || $child['actual_amount']!=$p['actual_amount']
                        || trim($child['tid_no'])!==trim($p['tid_no']) || (!empty($child['statement_id']) && ($action==='Link'||$child['id']!=$receipt)))
                        throw new Exception('Receipt changed or already linked.');
                }
                if ($amount<=0) throw new Exception('Invalid amount.');
                if ($action==='Link') {
                    $category=$this->rows('SELECT action_name FROM master_recovery_events WHERE statement_id=? AND receipt_id=0 AND action_name<>"Import" ORDER BY id DESC LIMIT 1',array($id));
                    if ($category && !in_array($category[0]['action_name'],array('Unknown','Fee'),true)) throw new Exception('Review the classification first.');
                    $tid=trim($p['tid_no']);
                    if ($amount>$credit-$used || $tid==='' || (strcasecmp(trim($b['reference_no']),$tid)!==0 &&
                        !preg_match('/(?<![a-z0-9])'.preg_quote($tid,'/').'(?![a-z0-9])/i',$b['description']))) throw new Exception('TID or amount mismatch.');
                    $newId=$id;
                    $used+=$amount;
                } else {
                    $events=$this->rows('SELECT * FROM master_recovery_events WHERE receipt_id=? ORDER BY id DESC LIMIT 1',array($receipt));
                    if (!$events || $events[0]['id']!=$body['event'] || $events[0]['action_name']!=='Link' || $events[0]['statement_id']!=$id ||
                        $events[0]['amount']!=$p['actual_amount'] || $p['statement_id']!=$id || $amount>$used) throw new Exception('Only the current report link can be undone.');
                    $newId=null;
                    $used-=$amount;
                }
                $this->db->where('id',$receipt)->update('payments',array('statement_id'=>$newId));
                $this->db->where('id',$id)->update('bank_reconciliation_statement',array('tagged_amount'=>$used/100));
            } else throw new Exception('Invalid action.');
            $this->logEvent($id,$receipt,$action,$amount/100,$user,$reason);
            if (!$this->db->trans_status() || !$this->db->trans_commit()) throw new Exception('Save failed.');
        } catch(Exception $e) {
            $this->db->trans_rollback();
            throw $e;
        }
    }
}
