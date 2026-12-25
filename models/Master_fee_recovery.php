<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Master_fee_recovery extends CI_Model
{
    const START = '2026-12-01';

    public function report($q, $campuses, $accounts)
    {
        $q += array('from'=>'', 'to'=>'', 'detail'=>'', 'search'=>'', 'offset'=>0);
        foreach ($q as $value) {
            if (!is_scalar($value)) throw new InvalidArgumentException('Invalid filter.');
        }
        foreach (array('from','to') as $key) {
            $date = is_string($q[$key]) ? DateTime::createFromFormat('!Y-m-d', $q[$key]) : false;
            if (!$date || $date->format('Y-m-d') !== $q[$key]) throw new InvalidArgumentException('Select valid dates.');
        }
        if ($q['from'] < self::START || $q['to'] < $q['from']) throw new InvalidArgumentException('Select dates from 01-12-2026 onwards.');
        $pendingOnly = isset($q['tag_status']) && $q['tag_status']==='Pending';
        if ($pendingOnly) {
            $credits = $this->pendingCredits($q,$accounts);
            return !empty($q['detail']) ? $credits : array('rows'=>array(),'pending_rows'=>$credits['rows']);
        }
        $where = array('day_key BETWEEN ? AND ?');
        $args = array($q['from'], $q['to']);
        foreach (array('campus_id'=>$campuses, 'account_id'=>$accounts) as $field=>$ids) {
            if ($ids === null) continue;
            $allowed = array_filter(array_map('intval',$ids),function($n){return $n>0;});
            $clause = $allowed ? $field.' IN ('.implode(',', $allowed).')' : '0=1';
            $where[] = $field === 'account_id' ? "(mode='Cash' OR $clause)" : $clause;
        }
        foreach (array('campus_id','account_id','mode','tag_status','cash_status','course_id','session_name','class_id') as $field) {
            if (!isset($q[$field]) || $q[$field] === '') continue;
            $where[] = $field.' = ?';
            $args[] = $q[$field];
        }
        if (isset($q['institution']) && $q['institution']!=='') {
            $where[]="TRIM(SUBSTRING_INDEX(campus_name,'(',1))=?";
            $args[]=$q['institution'];
        }
        if (!empty($q['bank_only'])) $where[] = "mode <> 'Cash'";
        if (!empty($q['detail'])) $where[] = !empty($q['exceptions']) ? "tag_status='Exception'" : "tag_status<>'Exception'";
        $sql = ' FROM ('.$this->receipts().') receipts WHERE '.implode(' AND ', $where);
        if (empty($q['detail'])) {
            $rows = $this->db->query("SELECT day_key, account_id, mode, tag_status, cash_status, SUM(amount) AS amount, COUNT(*) AS receipts
                $sql GROUP BY day_key,account_id,mode,tag_status,cash_status ORDER BY day_key", $args)->result_array();
            $includePending = empty($q['tag_status'])
                && (empty($q['mode']) || $q['mode']==='Bank') && empty($q['cash_status']);
            $pending = $includePending ? $this->pendingCredits($q,$accounts) : array('rows'=>array());
            return array('rows'=>$rows,'pending_rows'=>$pending['rows']);
        }
        if (trim($q['search']) !== '') {
            $sql .= " AND LOCATE(?,CONCAT_WS(' ',student_name,roll_no,challans,receipt_no,tid,amount))>0";
            $args[] = trim($q['search']);
        }
        $offset = max(0,(int)$q['offset']);
        $rows = $this->db->query("SELECT * $sql ORDER BY day_key DESC,receipt_id DESC LIMIT 51 OFFSET $offset", $args)->result_array();
        $more=count($rows)>50;
        $rows=array_slice($rows,0,50);
        if ($rows && $this->db->table_exists('master_recovery_events')) {
            $ids=implode(',',array_map('intval',array_column($rows,'statement_id')));
            $events=$this->db->query("SELECT * FROM master_recovery_events WHERE statement_id IN ($ids) AND action_name='Link' ORDER BY id")->result_array();
            $byReceipt=array();
            foreach ($events as $e) $byReceipt[$e['statement_id'].':'.$e['receipt_id']]=$e;
            foreach ($rows as &$row) {
                $k=$row['statement_id'].':'.$row['receipt_id'];
                if (isset($byReceipt[$k])) {
                    $row['tagged_by']=$byReceipt[$k]['actor_name'];
                    $row['tagged_at']=$byReceipt[$k]['created_at'];
                    $row['remarks']=$byReceipt[$k]['reason'];
                }
            }
            unset($row);
        }
        return array('rows'=>$rows,'more'=>$more);
    }

    // Statement credits have no student or campus until allocated. Keep them out of fee totals.
    private function pendingCredits($q, $accounts)
    {
        $args = array($q['from'], $q['to']);
        $credit = "CAST(REPLACE(b.credit,',','') AS DECIMAL(18,2))";
        $where = array('b.trans_date BETWEEN ? AND ?', "$credit > 0",
            "UPPER(TRIM(COALESCE(b.tagged_amount,''))) IN ('','NULL') OR TRIM(b.tagged_amount) REGEXP '^0+([.]0+)?$'",
            'NOT EXISTS (SELECT 1 FROM payments p WHERE p.statement_id=b.id)',
            'NOT EXISTS (SELECT 1 FROM bank_reconciliation_statement t WHERE t.bank_transfer_id=b.id)');
        if ($accounts !== null) {
            $ids = array_filter(array_map('intval',$accounts),function($id){return $id>0;});
            $where[] = $ids ? 'b.account_id IN ('.implode(',', $ids).')' : '0=1';
        }
        if (isset($q['account_id']) && $q['account_id'] !== '') {
            $where[] = 'b.account_id=?';
            $args[] = (int)$q['account_id'];
        }
        foreach (array('closing_id','cash_deposit_id','bank_transfer_id','expense_id','statement_id','related_to',
            'paypro_id','payment_id','salary_expense_ids','profit_distribution_id','loan_id','is_council_fee',
            'reversal_payroll_id','reversal_payroll_trans_id','reversal_payroll_expense_id') as $field) {
            $where[] = "UPPER(TRIM(COALESCE(b.$field,''))) IN ('','0','NULL')";
        }
        if ($this->db->table_exists('paypro_bank_channel_tags')) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM paypro_bank_channel_tags t WHERE t.bank_trans_id=b.id)';
        }
        if ($this->db->table_exists('expenses') && $this->db->field_exists('bank_statement_id','expenses')) {
            $where[] = 'NOT EXISTS (SELECT 1 FROM expenses e WHERE e.bank_statement_id=b.id)';
        }
        if ($this->db->table_exists('master_recovery_events')) {
            $where[] = "COALESCE((SELECT e.action_name FROM master_recovery_events e
                WHERE e.statement_id=b.id AND e.receipt_id=0 AND e.action_name<>'Import'
                ORDER BY e.id DESC LIMIT 1),'Unknown')='Unknown'";
        }
        $sql = ' FROM bank_reconciliation_statement b JOIN accounts a ON a.id=b.account_id AND a.type=1 WHERE ('
            .implode(') AND (',$where).')';
        if (empty($q['detail'])) {
            return array('rows'=>$this->db->query("SELECT b.trans_date day_key,b.account_id,
                SUM($credit) amount, COUNT(*) entries $sql GROUP BY b.trans_date,b.account_id ORDER BY b.trans_date,b.account_id",$args)->result_array());
        }
        if (trim($q['search']) !== '') {
            $sql .= " AND LOCATE(?,CONCAT_WS(' ',a.account_name,b.id,b.statement_no,b.reference_no,b.description,b.credit,$credit))>0";
            $args[] = trim($q['search']);
        }
        $offset = max(0,(int)$q['offset']);
        $rows = $this->db->query("SELECT b.id statement_id,b.statement_no,b.trans_date day_key,b.account_id,
            a.account_name,b.reference_no,b.description,$credit amount $sql
            ORDER BY b.trans_date DESC,b.id DESC LIMIT 51 OFFSET $offset",$args)->result_array();
        return array('rows'=>array_slice($rows,0,50),'more'=>count($rows)>50);
    }

    private function receipts()
    {
        // Merged challans repeat the full receipt amount on each installment.
        // Keep the statement link even when it was saved on just one child.
        // Use the same collection day as the campus closing, including backdated fees.
        $cashDay = "CASE WHEN LOWER(TRIM(fee_pay_through)) IN ('college','cash')
            AND actual_paid_date > '0000-00-00' THEN DATE(actual_paid_date) ELSE paid_date END";
        $paid = "SELECT MAX($cashDay) receipt_day,
                MAX(NULLIF(NULLIF(TRIM(closing_id),'0'),'')) closing_ref,
                COUNT(DISTINCT NULLIF(NULLIF(TRIM(closing_id),'0'),'')) closing_count,
                MIN(id) receipt_id, student_id, MAX(merged_challan) merge_id,
                MAX(CAST(actual_amount AS DECIMAL(18,2))) amount,
                MAX(paid_date) paid_date, MAX(actual_paid_date) entry_date,
                MAX(NULLIF(submitted_fee_campus_id,0)) campus, MAX(statement_id) statement_id,
                MAX(settlement_payment_id) settlement_payment_id,
                MAX(LOWER(TRIM(fee_pay_through))) channel, MAX(bank_details) bank_details,
                MAX(tid_no) tid, MAX(receipt_no) receipt_no, MAX(paid_by) received_by,
                GROUP_CONCAT(DISTINCT challan_no ORDER BY challan_no SEPARATOR ', ') challans,
                GROUP_CONCAT(DISTINCT payment_comment SEPARATOR ' / ') fee
            FROM payments WHERE paid=1 AND $cashDay >= '2026-12-01'
            GROUP BY student_id, CASE WHEN COALESCE(merged_challan,'') IN ('','0')
                THEN CONCAT('p',id) ELSE CONCAT('m',merged_challan) END";
        $join = '';
        $link = 'r.statement_id';
        if ($this->db->table_exists('paypro_bank_channel_tags')) {
            // Only a unique bank link for the settlement channel is conclusive.
            $join = " LEFT JOIN settlement_payments sp ON sp.id=r.settlement_payment_id
                LEFT JOIN (SELECT t.settlement_id,t.paid_via,MIN(t.bank_trans_id) bank_id
                    FROM paypro_bank_channel_tags t JOIN bank_reconciliation_statement b
                    ON b.id=t.bank_trans_id AND b.paypro_id=t.settlement_id
                    GROUP BY t.settlement_id,t.paid_via HAVING COUNT(*)=1) pp
                ON pp.settlement_id=sp.settlement_id AND pp.paid_via=TRIM(sp.paid_via)";
            $link = 'COALESCE(NULLIF(r.statement_id,0),pp.bank_id)';
        }
        // Legacy bank receipts can have whitespace in the TID and no saved link.
        // A unique matching credit is evidence for Pending only. Never write a tag.
        $candidate = "r.channel='bank' AND COALESCE(r.statement_id,0)=0
            AND TRIM(r.tid) REGEXP '^[[:alnum:]]+$'
            AND (SELECT COUNT(*) FROM bank_reconciliation_statement x
                WHERE x.account_id=a.id AND x.trans_date=r.paid_date
                AND CAST(REPLACE(x.credit,',','') AS DECIMAL(18,2))=r.amount
                AND COALESCE(x.tagged_amount,0)=0 AND COALESCE(x.closing_id,0)=0
                AND COALESCE(x.bank_transfer_id,0)=0 AND COALESCE(x.cash_deposit_id,0)=0
                AND COALESCE(x.paypro_id,0)=0 AND COALESCE(x.payment_id,0)=0
                AND COALESCE(x.statement_id,0)=0 AND COALESCE(x.expense_id,0)=0
                AND (TRIM(x.reference_no)=TRIM(r.tid) OR x.description REGEXP
                    CONCAT('(^|[^[:alnum:]])',CASE WHEN TRIM(r.tid) REGEXP '^[[:alnum:]]+$' THEN TRIM(r.tid) ELSE ' ' END,'([^[:alnum:]]|$)'))
                AND NOT EXISTS (SELECT 1 FROM payments other WHERE other.paid=1 AND
                    (other.statement_id=x.id OR (other.paid_date=r.paid_date AND other.bank_details=r.bank_details
                     AND TRIM(other.tid_no)=TRIM(r.tid) AND other.id<>r.receipt_id
                     AND (other.student_id<>r.student_id OR COALESCE(other.merged_challan,'')=''
                         OR NOT (other.merged_challan <=> r.merge_id))))))=1";
        return "SELECT r.receipt_id,r.student_id,r.amount,r.paid_date,r.entry_date,r.tid,r.receipt_no,r.received_by,r.challans,r.fee,
            COALESCE(b.trans_date,r.receipt_day) day_key,b.trans_date bank_date,b.id statement_id,
            COALESCE(c.campus_id,0) campus_id,COALESCE(c.campus_name,'Unassigned') campus_name,
            CONCAT_WS(' ',s.first_name,s.last_name) student_name,s.roll_no,s.course_id,co.course_name,
            s.class_id,cl.name class_name,cl.session session_name,
            CASE WHEN r.channel IN ('college','cash') THEN -1 ELSE COALESCE(b.account_id,a.id,0) END account_id,
            CASE WHEN r.channel IN ('college','cash') THEN 'Cash' WHEN r.channel IN ('pay_pro','paypro') THEN 'PayPro'
                WHEN r.channel='hbl' THEN 'HBL' ELSE 'Bank' END mode,
            CASE WHEN r.channel IN ('college','cash') THEN 'Cash' WHEN b.id IS NOT NULL THEN 'Tagged' WHEN r.channel IN ('hbl','pay_pro','paypro') OR ($candidate) THEN 'Awaiting link' ELSE 'Exception' END tag_status,
            CASE WHEN r.channel IN ('college','cash') THEN r.closing_ref END closing_ref,
            cp.closing_date, cp.closed_by,
            CASE WHEN r.channel IN ('college','cash') THEN
                CASE WHEN r.closing_ref IS NULL THEN 'Not closed'
                     WHEN cp.close_type='2' AND cp.verified=1 THEN 'Cash in hand'
                     WHEN cp.close_type='2' THEN 'Cash pending verification'
                     WHEN cp.close_type='1' THEN 'Bank closing'
                     WHEN cp.close_type='3' THEN 'PayPro closing'
                     ELSE 'Check closing' END END cash_status
            FROM ($paid) r $join
            LEFT JOIN (
                SELECT campus_id,campus_closing_id,MAX(close_type) close_type,MAX(closed_by) closed_by,
                    MAX(CONCAT(for_year,'-',LPAD(for_month,2,'0'),'-',LPAD(for_day,2,'0'))) closing_date,
                    MAX(UPPER(TRIM(COALESCE(checked_by,''))) NOT IN ('','0','NULL')) verified
                FROM closing_perday GROUP BY campus_id,campus_closing_id HAVING COUNT(*)=1
            ) cp ON r.channel IN ('college','cash') AND r.closing_count=1
                AND cp.campus_id=r.campus AND cp.campus_closing_id=r.closing_ref
            LEFT JOIN bank_reconciliation_statement b ON b.id=$link AND b.credit>0
                AND COALESCE(b.closing_id,0)=0 AND COALESCE(b.bank_transfer_id,0)=0
                AND r.channel NOT IN ('college','cash')
            LEFT JOIN (SELECT account_name,MIN(id) id FROM accounts WHERE type=1 GROUP BY account_name HAVING COUNT(*)=1) a
                ON a.account_name=r.bank_details
            LEFT JOIN campuses c ON c.campus_id=r.campus
            LEFT JOIN students s ON s.student_id=r.student_id
            LEFT JOIN classes cl ON cl.class_id=s.class_id
            LEFT JOIN courses co ON co.course_id=s.course_id";
    }
}
