<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class Recovery_import
{
    public function read($file)
    {
        if (!$file || $file['error'] || !is_uploaded_file($file['tmp_name']) || $file['size']>5242880) throw new Exception('Select a statement up to 5 MB.');
        $path=$file['tmp_name'];
        $ext=strtolower(pathinfo($file['name'],PATHINFO_EXTENSION));
        if ($ext==='csv') {
            $stream=fopen($path,'r');
            $rows=array();
            while (($r=fgetcsv($stream))!==false) {
                if (count($rows)>5000 || count($r)>50) throw new Exception('Maximum 5000 rows and 50 columns.');
                $rows[]=$r;
            }
            fclose($stream);
        } elseif ($ext==='xlsx' || $ext==='xls') {
            require_once APPPATH.'libraries/PHPExcel.php';
            if ($ext==='xlsx') {
                $zip=new ZipArchive();
                if ($zip->open($path)!==true) throw new Exception('Invalid workbook.');
                $size=0;
                for ($i=0;$i<$zip->numFiles;$i++) {
                    $item=$zip->statIndex($i);
                    $size+=$item['size'];
                    if ($size>12000000) throw new Exception('Workbook too large. Use CSV.');
                    if (preg_match('/\.(xml|rels)$/i',$item['name']) && preg_match('/<!DOCTYPE|<!ENTITY/i',$zip->getFromIndex($i))) throw new Exception('Unsupported workbook.');
                }
                $zip->close();
            }
            $reader=PHPExcel_IOFactory::createReader($ext==='xlsx'?'Excel2007':'Excel5');
            $reader->setReadDataOnly(true);
            $info=$reader->listWorksheetInfo($path);
            if (!$info || $info[0]['totalRows']>5000 || $info[0]['totalColumns']>50) throw new Exception('Maximum 5000 rows and 50 columns.');
            $reader->setLoadSheetsOnly(array($info[0]['worksheetName']));
            $book=$reader->load($path);
            $rows=$book->getSheet(0)->toArray('',false,false,false);
            $book->disconnectWorksheets();
        } else throw new Exception('Use CSV, XLS or XLSX.');
        return $this->parse($rows);
    }

    public function parse($rows)
    {
        $out=array(); $map=array();
        foreach ($rows as $index=>$row) {
            $cells=array_map('trim',$row);
            if (!$map) {
                $keys=array();
                foreach ($cells as $i=>$text) {
                    $key=strtolower(preg_replace('/[^a-zA-Z]/','',$text));
                    $aliases=array('transactiondate'=>'date','transdate'=>'date','details'=>'description','narration'=>'description','particulars'=>'description',
                        'creditamount'=>'credit','deposit'=>'credit','creditpkr'=>'credit','reference'=>'reference_no','referenceno'=>'reference_no',
                        'transactionid'=>'reference_no','tid'=>'reference_no','instrumentdocno'=>'reference_no','runningbalance'=>'balance');
                    if (isset($aliases[$key])) $key=$aliases[$key];
                    if (in_array($key,array('date','description','credit','balance','reference_no'),true)) {
                        if (isset($keys[$key])) throw new Exception('Duplicate statement header.');
                        $keys[$key]=$i;
                    }
                }
                if (isset($keys['date'],$keys['credit'],$keys['description'])) $map=$keys;
                continue;
            }
            $credit=isset($cells[$map['credit']])?$cells[$map['credit']]:'';
            if ($credit==='' || $credit==='-') continue;
            if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:\.[0-9]{1,2})?$/D',$credit)) throw new Exception('Invalid credit on row '.($index+1));
            $credit=str_replace(',','',$credit);
            if ($credit==0) continue;
            $date=isset($cells[$map['date']])?$cells[$map['date']]:'';
            if (is_numeric($date) && $date>=40000 && $date<100000) $date=gmdate('Y-m-d',((int)$date-25569)*86400);
            $date=str_replace('/','-',$date);
            $dt=DateTime::createFromFormat('!'.(strlen($date)===10 && $date[4]==='-'?'Y-m-d':'d-m-Y'),$date);
            $err=DateTime::getLastErrors();
            if (!$dt || !empty($err['warning_count']) || $dt->format('Y-m-d')<'2026-12-01' || $dt->format('Y-m-d')>date('Y-m-d') || empty($cells[$map['description']])) throw new Exception('Check date and description on row '.($index+1));
            $out[]=array('trans_date'=>$dt->format('Y-m-d'),'description'=>$cells[$map['description']],
                'credit'=>number_format((float)$credit,2,'.',''),'debit'=>'0',
                'reference_no'=>isset($map['reference_no'],$cells[$map['reference_no']])?$cells[$map['reference_no']]:'',
                'balance'=>isset($map['balance'],$cells[$map['balance']])?$cells[$map['balance']]:'');
        }
        if (json_encode($out)===false) throw new Exception('Use UTF-8 encoding.');
        if (!$out) throw new Exception('No credits found. Use Date, Description and Credit headers.');
        return $out;
    }

    public function key($row)
    {
        return $row['trans_date'].'|'.number_format((float)str_replace(',','',$row['credit']),2,'.','').'|'.
            strtolower(preg_replace('/\s+/',' ',trim($row['description'])));
    }

    public function run($db,$review,$account,$lines,$user,$confirm)
    {
        if (!$db->trans_begin()) throw new Exception('Transaction unavailable.');
        try {
            $a=$db->query('SELECT id FROM accounts WHERE id=? AND type=1 FOR UPDATE',array($account))->row_array();
            if (!$a) throw new Exception('Choose a bank account.');
            $dates=array_column($lines,'trans_date');
            $old=$db->query('SELECT trans_date,credit,reference_no,description FROM bank_reconciliation_statement WHERE account_id=? AND trans_date BETWEEN ? AND ?',array($account,min($dates),max($dates)))->result_array();
            $seen=array();$refs=array();$new=array();
            foreach (array($old,$lines) as $index=>$batch) foreach ($batch as $line) {
                $key=$this->key($line);
                $ref=strtolower(trim((string)$line['reference_no']));
                $rk=$line['trans_date'].'|'.$ref;
                if ($index && !isset($seen[$key]) && ($ref==='' || $ref==='0' || !isset($refs[$rk]))) $new[]=$line;
                $seen[$key]=true;
                if ($ref!=='' && $ref!=='0') $refs[$rk]=true;
            }
            $digest=hash('sha256',$account.'|'.json_encode($new));
            $result=array('digest'=>$digest,'count'=>count($new),'duplicates'=>count($lines)-count($new),'amount'=>array_sum(array_column($new,'credit')),'sample'=>array_slice($new,0,5));
            if (!$confirm) { $db->trans_rollback(); return $result; }
            if (!$new || !hash_equals($digest,$confirm)) throw new Exception('Statement changed. Preview again.');
            $actor=trim($user['first_name'].' '.$user['last_name']);
            $db->insert('statement_upload_record',array('date'=>date('Y-m-d'),'account_id'=>$account,'file'=>'json_upload','add_by'=>$actor));
            $batch=$db->insert_id();
            foreach ($new as $line) {
                $db->insert('bank_reconciliation_statement',$line+array('account_id'=>$account,'statement_no'=>$batch,'tagged_amount'=>'0'));
                $review->logEvent($db->insert_id(),0,'Import',$line['credit'],$user,'Statement #'.$batch);
            }
            if (!$db->trans_status() || !$db->trans_commit()) throw new Exception('Import failed.');
            return $result;
        } catch(Exception $e) {
            $db->trans_rollback();
            throw $e;
        }
    }
}
