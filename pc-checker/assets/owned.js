'use strict';

function openOwnedForm({category,title,row,references,html,open,save}) {
    const schema = JSON.parse(document.querySelector('#manual-data').textContent);
    const fields = schema.fields[category];
    const help = {
        cpu:'Lihat nama prosesor di Task Manager Windows pada tab Performance. Periksa socket dan acuan daya pada dokumen resmi model.',
        gpu:'Buka Task Manager › Performance › GPU. Untuk panjang dan konektor, periksa varian kartu pada label atau situs produsen.',
        board:'Cari BaseBoard Product di System Information, tab Mainboard CPU-Z, atau label motherboard.',
        ram:'Task Manager › Performance › Memory menampilkan sebagian informasi RAM. Periksa label modul untuk konfigurasi kit.',
        psu:'Baca label luar PSU, dokumen pembelian, atau spesifikasi resmi. Unit PSU tidak perlu dibuka.',
        storage:'Lihat model drive di Device Manager. Periksa protokol dan ukuran fisiknya di dokumentasi produsen.',
        cooler:'Lihat label atau bukti pembelian. Cocokkan tinggi, socket dan braket dengan dokumentasi model.',
        case:'Gunakan manual casing untuk memeriksa batas panjang, dudukan drive dan posisi radiator.'
    };
    let ref = row?.manual?.referenceId ?? (row?.source === 'owned' ? row.referenceId : null);
    let edited = new Set(row?.manual?.edited || []);
    const initial = row?.manual?.values || schema.references[ref] || {};
    const label = f => html(f.label);
    function field(f) {
        const key = f.key;
        let control;
        if (f.type === 'multi') {
            control = '<fieldset><legend>'+label(f)+'</legend>'+f.options.map(v=>'<label><input type="checkbox" name="'+key+'" value="'+html(v)+'"> '+html(v)+'</label>').join('')+'</fieldset>';
        } else {
            if (f.type === 'select') control='<select name="'+key+'"><option value="">Tidak diketahui</option>'+f.options.map(v=>'<option>'+html(v)+'</option>').join('')+'</select>';
            else control='<input name="'+key+'" '+(f.type==='text'?'maxlength="120"':'type="number" min="0" max="1000000" step="'+(f.type==='int'?'1':'any')+'"')+' placeholder="Opsional">';
            control='<label class="field">'+label(f)+control+'</label>';
        }
        return '<div data-field="'+key+'">'+control+'</div>';
    }
    const essential = {cpu:2,board:3,gpu:3,ram:4,psu:2,storage:7,cooler:5,case:2}[category];
    open(title,'<form id="owned-form"><label class="field">Nama atau model komponen<input name="name" required maxlength="120" placeholder="Misalnya '+html(Object.values(references).find(m=>m.category===category)?.name||title)+'"></label><div id="model-hints"></div><p class="hint">Cukup isi nama model jika spesifikasi belum diketahui.</p><div class="manual-grid">'+fields.slice(0,essential).map(field).join('')+'</div>'+
        (['ram','storage'].includes(category)?'<label class="field">Jumlah '+(category==='ram'?'kit atau unit':'drive')+'<input name="quantity" type="number" min="1" max="99" step="1" required value="'+(row?.qty||1)+'"></label>':'')+
        (fields.length>essential?'<details><summary>Spesifikasi Lanjutan</summary><div class="manual-grid">'+fields.slice(essential).map(field).join('')+'</div></details>':'')+
        '<details><summary>Cara mengetahui spesifikasi</summary><p>'+help[category]+'</p></details><p id="manual-origin" class="hint"></p><div class="dialog-buttons"><button type="button" class="outline" data-action="close">Batal</button><button class="primary">Simpan komponen</button></div></form>');
    const form=document.querySelector('#owned-form'), hints=form.querySelector('#model-hints');
    const controls=k=>[...form.querySelectorAll('[name="'+k+'"]')];
    function sync() {
        for(const f of fields.filter(f=>f.when)) {
            const visible=form.elements[f.when[0]].value===f.when[1];
            form.querySelector('[data-field="'+f.key+'"]').hidden=!visible;
            controls(f.key).forEach(el=>el.disabled=!visible);
        }
        form.querySelector('#manual-origin').textContent=ref?'Acuan: '+references[ref].name+(edited.size?' · Ada isian pengguna':''):'';
    }
    function fill(values) {
        for(const [k,v] of Object.entries(values)) for(const el of controls(k)) {
            if(el.type==='checkbox') el.checked=Array.isArray(v)&&v.includes(el.value);
            else el.value=v??'';
        }
        sync();
    }
    fill(initial);
    function snapshot() {
        const fields=[...new FormData(form)];
        const changedOrigin=[...edited].filter(key=>fields.some(([k,v])=>k===key && v!=='' && k!=='quantity') && row?.manual?.provenance?.[key]==='reference').sort();
        return JSON.stringify([ref,fields,changedOrigin,[...form.elements].some(el=>el.validity?.badInput)]);
    }
    const baseline=snapshot();
    form.addEventListener('input',e=>{
        edited.add(e.target.name);sync();
        if(e.target.name==='name') {
            const q=e.target.value.trim().toLowerCase();
            hints.innerHTML=q?Object.entries(references).filter(([,m])=>m.category===category && m.name.toLowerCase().includes(q)).slice(0,5)
                .map(([id,m])=>'<button class="text-action" type="button" data-ref="'+html(id)+'">Isi dari referensi · '+html(m.name)+'</button>').join(''):'';
        }
    });
    hints.onclick=e=>{const b=e.target.closest('[data-ref]');if(b){ref=b.dataset.ref;edited.clear();fill(schema.references[ref]);hints.replaceChildren();}};
    form.onsubmit=e=>{
        e.preventDefault();const values={name:form.elements.namedItem('name').value.trim()};
        if(!values.name){form.elements.namedItem('name').focus();return;}
        for(const f of fields) {
            const inputs=controls(f.key).filter(el=>!el.disabled);
            values[f.key]=f.type==='multi'?inputs.filter(el=>el.checked).map(el=>el.value):inputs[0]?.value||null;
        }
        save({source:'owned',id:row?.manual?row.id:'manual-'+crypto.randomUUID(),qty:Number(form.elements.quantity?.value||1),manual:{values,referenceId:ref,edited:[...edited]}});
    };
    form.elements.namedItem('name').focus();
    return ()=>snapshot()!==baseline;
}