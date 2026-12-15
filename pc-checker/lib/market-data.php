<?php
declare(strict_types=1);

function checkerListingSpecs(string $category, array $attributes): array
{
    $spec=[];
    foreach ($attributes as $pair) {
        $label=strtolower(trim($pair['label']));
        $value=trim($pair['nilai']);
        if ($category==='cpu') {
            if ($label==='socket' && preg_match('/^(AM[2-5]\+?|LGA\s?\d{3,4}|sTRX4|TR4)$/i',$value)) $spec['socket']=strtoupper(str_replace(' ','',$value));
            if ($label==='tdp' && preg_match('/^(\d+)\s*W$/i',$value,$m)) {$spec['power']=(int)$m[1];$spec['powerBasis']='TDP';}
            if ($label==='cores / threads' && preg_match('~^(\d+)\s*cores?\s*/\s*(\d+)\s*threads?$~i',$value,$m)) {$spec['cores']=(int)$m[1];$spec['threads']=(int)$m[2];}
        } elseif ($category==='gpu') {
            if ($label==='graphics engine') $spec['chip']=$value;
            if ($label==='video memory' && preg_match('/^(\d+)\s*GB\b/i',$value,$m)) $spec['vram']=(int)$m[1];
            if ($label==='min. psu' && preg_match('/^(\d+)\s*W$/i',$value,$m)) $spec['recommendedPsu']=(int)$m[1];
        } elseif ($category==='ram') {
            if ($label==='tipe' && preg_match('/^DDR([2-5])(?:\s+(\d+)\s*(?:MHz|MT\/s))?$/i',$value,$m)) {
                $spec['ddr']='DDR'.$m[1];if(isset($m[2])) $spec['speed']=(int)$m[2];
            }
            if ($label==='kapasitas' && preg_match('/^(\d+)\s*GB(?:\s*\((\d+)\s*[x×]\s*(\d+)\s*GB\))?$/iu',$value,$m)) {
                $spec['capacity']=(int)$m[1];if(isset($m[3]) && (int)$m[2]*(int)$m[3]===$spec['capacity']) $spec['sticks']=(int)$m[2];
            }
        }
    }
    return $spec;
}

function checkerCatalog(): array
{
    $user=getCurrentUser();
    if (!$user) throw new RuntimeException('Sesi berakhir.');
    $hardware=json_decode(file_get_contents(__DIR__.'/../fixtures/hardware.json'),true,512,JSON_THROW_ON_ERROR);
    $stmt=getDbConnection()->prepare("SELECT k.id AS line_id,k.kuantitas,p.id AS product_id,p.nama_produk,p.harga,p.stok,p.status_produk,
        p.kondisi,p.deskripsi,COALESCE(NULLIF(p.foto,''),(SELECT pf.path_foto FROM produk_foto pf WHERE pf.id_produk=p.id ORDER BY pf.urutan,pf.id LIMIT 1)) AS image,
        kt.nama_kategori,u.nama AS seller FROM keranjang k JOIN produk p ON p.id=k.id_produk
        JOIN kategori kt ON kt.id=p.id_kategori JOIN pengguna u ON u.id=p.id_penjual
        WHERE k.id_pembeli=? AND k.kuantitas>0 ORDER BY k.id");
    $stmt->execute([$user['id']]);
    $map=['gpu'=>'gpu','cpu'=>'cpu','ram'=>'ram','motherboard'=>'board','cpu cooler'=>'cooler','power supply'=>'psu','storage'=>'storage','casing'=>'case','pc case'=>'case'];
    $cart=$listings=[];
    foreach ($stmt as $row) {
        $category=$map[strtolower(trim($row['nama_kategori']))] ?? null;
        if (!$category) continue;
        $id='produk-'.$row['product_id'];
        $specs=checkerListingSpecs($category,parseDeskripsiProduk($row['deskripsi'])['spesifikasi']);
        $matches=[];
        foreach ($hardware as $ref=>$model) {
            if ($model['category']===$category && empty($model['profile']) && strcasecmp(trim($model['name']),trim($row['nama_produk']))===0
                    && !array_diff_assoc($specs,array_intersect_key($model,$specs))) $matches[]=$ref;
        }
        $photo=trim((string)$row['image']);
        $listings[$id]=['productId'=>(int)$row['product_id'],'cartItemId'=>(int)$row['line_id'],'category'=>$category,
            'model'=>count($matches)===1?$matches[0]:null,'name'=>$row['nama_produk'],'specs'=>$specs,
            'price'=>$row['harga']===null?null:(int)$row['harga'],'stock'=>$row['status_produk']==='tersedia'?(int)$row['stok']:0,
            'seller'=>$row['seller'],'condition'=>$row['kondisi'],'image'=>preg_match('~^(?:uploads|assets)/[\w ./()-]+$~u',$photo) && !str_contains($photo,'..')?$photo:null];
        $cart[$id]=(int)$row['kuantitas'];
    }
    return compact('hardware','listings','cart');
}
