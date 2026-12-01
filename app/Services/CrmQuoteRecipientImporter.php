<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

class CrmQuoteRecipientImporter
{
    public function read(?UploadedFile $file, ?string $text = null): array
    {
        if ($file && strtolower($file->getClientOriginalExtension()) === 'xlsx') {
            $rows = $this->xlsx($file);
        } else {
            $handle = $file ? fopen($file->getRealPath(),'rb') : fopen('php://temp','w+');
            if (!$handle) throw ValidationException::withMessages(['recipients'=>'No pudimos leer la lista.']);
            if (!$file) { fwrite($handle,(string)$text); rewind($handle); }
            try {
                $line = (string)fgets($handle); rewind($handle);
                $counts = [','=>substr_count($line,','),';'=>substr_count($line,';'),"\t"=>substr_count($line,"\t")];
                arsort($counts); $delimiter = array_key_first($counts); $rows=[];
                while (($row=fgetcsv($handle,0,$delimiter,'"',''))!==false) {
                    $rows[]=$row;
                    if (count($rows)>config('crm_quotes.max_import_rows',2000)+1) $this->tooMany();
                }
            } finally { fclose($handle); }
        }
        if (!$rows) throw ValidationException::withMessages(['recipients'=>'La lista está vacía.']);
        $headers = array_map(fn ($v)=>Str::snake(Str::lower(Str::ascii(trim(ltrim((string)$v,"\xEF\xBB\xBF"))))),$rows[0]);
        $aliases=['correo'=>'email','correo_electronico'=>'email','e_mail'=>'email','email_address'=>'email',
            'nombre'=>'name','nombres'=>'name','nombre_completo'=>'name','full_name'=>'name','first_name'=>'name',
            'apellido'=>'last_name','apellidos'=>'last_name'];
        $headers=array_map(fn ($v)=>$aliases[$v]??$v,$headers);
        $hasHeader=in_array('email',$headers,true);
        if (!$hasHeader && count($rows[0])>1) throw ValidationException::withMessages(['recipients'=>'Incluya una columna email o correo en la primera fila.']);
        $emailColumn=$hasHeader?array_search('email',$headers,true):0;
        $nameColumn=array_search('name',$headers,true); $lastColumn=array_search('last_name',$headers,true);
        $records=[];
        foreach ($rows as $index=>$row) {
            if ($hasHeader && $index===0) continue;
            if (!array_filter($row,fn ($v)=>trim((string)$v)!=='')) continue;
            $clean=static function ($value): string {
                $value=(string)$value;
                if (!mb_check_encoding($value,'UTF-8')) $value=mb_convert_encoding($value,'UTF-8','Windows-1252');
                return trim(str_replace("\0",'', $value));
            };
            $email=mb_strtolower($clean($row[$emailColumn]??''));
            $name=trim(($nameColumn!==false?$clean($row[$nameColumn]??''):'').' '.($lastColumn!==false?$clean($row[$lastColumn]??''):''));
            $records[]=['row_number'=>$index+1,'name'=>mb_substr(strip_tags($name),0,255),'email'=>mb_substr($email,0,254),
                'valid'=>strlen($email)<=254 && (bool)filter_var($email,FILTER_VALIDATE_EMAIL)];
            if (count($records)>config('crm_quotes.max_import_rows',2000)) $this->tooMany();
        }
        if (!$records) throw ValidationException::withMessages(['recipients'=>'La lista no contiene destinatarios.']);
        return $records;
    }

    private function xlsx(UploadedFile $file): array
    {
        $zip=new \ZipArchive;
        if ($zip->open($file->getRealPath())!==true) throw ValidationException::withMessages(['recipients'=>'El archivo Excel no es válido.']);
        try {
            $size=0;
            for($i=0;$i<$zip->numFiles;$i++) { $size+=(int)($zip->statIndex($i)['size']??0); if ($size>25*1024*1024) throw ValidationException::withMessages(['recipients'=>'El Excel descomprimido supera 25 MB. Divida la lista.']); }
        } finally { $zip->close(); }
        try {
            $reader=IOFactory::createReader('Xlsx'); $reader->setReadDataOnly(true);
            $sheets=$reader->listWorksheetInfo($file->getRealPath());
            if (!$sheets) throw new \RuntimeException();
            if ($sheets[0]['totalRows']>config('crm_quotes.max_import_rows',2000)+1) $this->tooMany();
            $reader->setLoadSheetsOnly($sheets[0]['worksheetName']);
            $reader->setReadFilter(new class implements IReadFilter {
                public function readCell($columnAddress,$row,$worksheetName='') {
                    return $row<=config('crm_quotes.max_import_rows',2000)+1 && strlen($columnAddress)===1;
                }
            });
            $book=$reader->load($file->getRealPath());
            try { return $book->getActiveSheet()->rangeToArray('A1:Z'.max(1,$sheets[0]['totalRows']),null,false,false); }
            finally { $book->disconnectWorksheets(); }
        } catch (ValidationException $error) { throw $error; }
        catch (\Throwable) { throw ValidationException::withMessages(['recipients'=>'No pudimos leer el Excel. Use la primera hoja con columnas nombre y email, o guarde la lista como CSV.']); }
    }

    private function tooMany(): never
    {
        throw ValidationException::withMessages(['recipients'=>'Se admiten hasta '.config('crm_quotes.max_import_rows',2000).' filas por lote. Divida la lista.']);
    }
}
