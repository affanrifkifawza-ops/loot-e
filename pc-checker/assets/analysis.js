const consumerStatus={conflict:'Tidak kompatibel',warning:'Perlu perhatian',unknown:'Belum dapat dipastikan',passed:'Kompatibel'};

function statusIcon(status) {
    const paths={conflict:'<circle cx="12" cy="12" r="9"/><path d="m9 9 6 6m0-6-6 6"/>',warning:'<path d="m12 3 10 17H2zM12 9v5m0 2v1"/>',passed:'<circle cx="12" cy="12" r="9"/><path d="m7.5 12 3 3 6-6"/>',unknown:'<circle cx="12" cy="12" r="9"/><path d="M12 11v6m0-10v1"/>'};
    return `<svg class="status-icon" viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${paths[status]}</svg>`;
}

function relationshipSummary(analysis,build,names) {
    const selected=category=>build[category].length>0;
    const groups=new Map();
    for(const rule of analysis?.rules||[]) {
        let keys=rule.categories;
        let title;
        if(rule.id.startsWith('power.')) {
            if(rule.id==='power.capacity') {
                keys=keys.filter(selected);
                if(!selected('psu') || keys.length<2) continue;
            }
            title='Power Supply & Rakitan';
        } else if(rule.id==='cooler.bracket') keys=['cpu','cooler'];
        else if(rule.id==='cooler.type') keys=['cooler','case'];
        else if(rule.id==='gpu.radiator') title='Graphics Card & Casing';
        else if(rule.id.startsWith('storage.') && keys.includes('board')) keys=['storage','board'];
        else if(rule.id==='ram.ddr' && !selected('board') && rule.status==='conflict') {
            keys=['ram']; title='Modul RAM';
        }
        if(!keys.every(selected)) continue;
        title??=keys.map(k=>names[k]).join(' & ');
        if(!groups.has(title)) groups.set(title,{title,rules:[],keys:[]});
        const group=groups.get(title);
        group.rules.push(rule);
        group.keys=[...new Set([...group.keys,...keys])];
    }
    const priority=['conflict','warning','unknown','passed'];
    const pairs=[...groups.values()];
    for(const pair of pairs) pair.status=priority.find(s=>pair.rules.some(r=>r.status===s));
    const covered=new Set(pairs.flatMap(p=>p.keys));
    const isolated=Object.keys(build).filter(k=>selected(k)&&!covered.has(k));
    const states=pairs.map(p=>p.status);
    if(isolated.length) states.push('unknown');
    return {pairs,status:priority.find(s=>states.includes(s))||'unknown',isolated};
}

function shoppingReason(rule,build) {
    const spec=(cat,key)=>rule.values.find(v=>v.field===key && build[cat].some(row=>row.entryId===v.entryId))?.value;
    switch(rule.id) {
        case 'cpu.socket': return `${build.cpu[0].name} membutuhkan motherboard ${spec('cpu','socket')}, sedangkan motherboard pilihanmu menggunakan ${spec('board','socket')}.`;
        case 'cpu.bios': return 'Motherboard mungkin perlu pembaruan BIOS sebelum processor ini bisa digunakan.';
        case 'ram.ddr': {
            const board=spec('board','ddr');
            return board && board!=='Lainnya'?`Motherboard membutuhkan ${board}. Ada RAM pilihanmu yang berbeda generasi.`:'Modul RAM pilihanmu menggunakan generasi DDR yang berbeda dan tidak bisa dipakai bersama.';
        }
        case 'ram.slots': return `Motherboard hanya memiliki ${spec('board','slots')} slot RAM. Kurangi jumlah modul atau pilih motherboard dengan lebih banyak slot.`;
        case 'ram.capacity': return `Kapasitas RAM yang dipilih melampaui batas motherboard (${spec('board','capacity')} GB).`;
        case 'ram.form': return 'Bentuk modul RAM tidak sesuai dengan slot motherboard.';
        case 'ram.ecc': return 'Jenis memori yang dipilih tidak didukung motherboard.';
        case 'case.board': return 'Ukuran motherboard tidak didukung casing yang dipilih.';
        case 'gpu.length': return `Graphics Card terlalu panjang untuk casing ini (${spec('gpu','length')} mm, ruang tersedia ${spec('case','gpuClearance')} mm).`;
        case 'gpu.slots': return 'Graphics Card terlalu tebal untuk ruang slot pada casing.';
        case 'gpu.interface': return 'Motherboard tidak menyediakan slot yang diperlukan Graphics Card.';
        case 'gpu.radiator': return 'Radiator dan kipas dapat mengurangi ruang untuk Graphics Card. Periksa posisi pemasangannya.';
        case 'cooler.socket': return `Cooler tidak mendukung socket ${spec('cpu','socket')} pada processor yang dipilih.`;
        case 'cooler.height': return 'Cooler terlalu tinggi sehingga casing tidak bisa ditutup.';
        case 'cooler.radiator': return 'Ukuran radiator cooler tidak didukung casing.';
        case 'cooler.bracket': return 'Pastikan perlengkapan pemasangan cooler untuk processor ini tersedia.';
        case 'psu.form': return 'Bentuk Power Supply tidak sesuai dengan dudukan casing.';
        case 'storage.sata': return 'Port SATA yang bisa digunakan pada motherboard tidak cukup untuk semua drive.';
        case 'storage.m2': return 'Jumlah drive M.2 melebihi slot yang tersedia pada motherboard.';
        case 'storage.protocol': return 'Jenis sambungan drive M.2 tidak didukung motherboard.';
        case 'storage.size': return 'Ukuran drive M.2 tidak cocok dengan dudukan pada motherboard.';
        case 'storage.bays': return 'Casing tidak memiliki cukup dudukan yang sesuai untuk semua drive.';
        case 'power.gpu': return 'Power Supply tidak menyediakan konektor daya yang dibutuhkan Graphics Card.';
        case 'power.atx': return 'Konektor daya utama untuk motherboard tidak mencukupi.';
        case 'power.eps': return 'Konektor daya processor pada Power Supply tidak mencukupi.';
        case 'power.sata': return 'Konektor daya Power Supply tidak cukup untuk semua drive SATA.';
        case 'power.vendor': return `Produsen Graphics Card merekomendasikan PSU ${spec('gpu','recommendedPsu')} W. PSU pilihanmu berkapasitas ${spec('psu','watts')} W.`;
        case 'power.capacity': return 'Kebutuhan komponen terlalu dekat dengan atau melebihi kapasitas Power Supply. Pilih PSU dengan cadangan daya lebih besar.';
        default: return rule.detail;
    }
}

function relationshipNotice(pair,build,names,esc,inline=false) {
    const problems=pair.rules.filter(r=>r.status==='conflict'||r.status==='warning');
    const fixes=[...new Set(problems.flatMap(r=>r.id.startsWith('power.')?['psu']:r.categories))].filter(k=>build[k].length);
    const reasons=[...new Set(problems.map(r=>shoppingReason(r,build)))];
    const socket=build.cpu[0]?.specs?.socket;
    if(socket && problems.some(r=>r.id==='cpu.socket')) reasons.push('Pilih motherboard yang mendukung socket '+socket+'.');
    const actions=fixes.map(k=>`<button class="${inline?'text-action':'outline'}" data-action="report-replace" data-key="${esc(k)}">Ganti ${esc(names[k])}</button>`).join('');
    return `<article class="${inline?'inline-check finding-conflict':'relation '+pair.status}"><strong>${esc(pair.title)}</strong>${reasons.map(v=>`<p>${esc(v)}</p>`).join('')}<div class="relation-actions">${actions}</div></article>`;
}

function replacementOffers(options,data,names,esc,rp) {
    return options.map(o=>{
        const listing=data.listings[o.id],model=listing.model?data.hardware[listing.model]:listing;
        return `<div class="suggestion"><div><strong>${esc(model.name)}</strong><p>${esc(listing.seller)} · ${rp(listing.price)} · Stok ${listing.stock}</p></div><button class="outline" data-action="recommend" data-key="${esc(o.category)}" data-i="${o.index}" data-id="${esc(o.id)}">Tinjau ${esc(names[o.category])}</button></div>`;
    }).join('');
}

function hardwareReport({analysis,summary,build,names,resolution,esc}) {
    const {pairs,status,isolated}=summary;
    if(!Object.values(build).some(rows=>rows.length)) return '<section id="hardware-results"><h3>Belum ada komponen yang diperiksa.</h3><p>Tambahkan komponen untuk mulai memeriksa rakitanmu.</p></section>';
    const conflicts=pairs.filter(p=>p.status==='conflict');
    const warnings=pairs.filter(p=>p.status==='warning');
    const unknown=pairs.filter(p=>p.status==='unknown'&&!p.rules[0].id.startsWith('power.'));
    const passed=pairs.filter(p=>p.status==='passed'&&!p.rules[0].id.startsWith('power.'));
    const subtitle=conflicts.length?`${conflicts.length} kombinasi komponen perlu diperbaiki.`:
        warnings.length?'Periksa hal berikut sebelum membeli.':
        !pairs.length?'Pilih komponen pasangannya untuk memeriksa kecocokan.':
        status==='passed'?'Komponen yang diperiksa dapat digunakan bersama.':'Sebagian komponen belum bisa dipastikan cocok.';
    const banner=`<div class="compat-banner ${status}">${statusIcon(status)}<div><h3>${consumerStatus[status]}</h3><p>${esc(subtitle)}</p></div></div>`;
    function notices(rows,state) {
        return rows.length?`<div class="relation-set ${state}" aria-label="${consumerStatus[state]}">${state===status?'':'<h4>'+consumerStatus[state]+'</h4>'}${rows.map(p=>relationshipNotice(p,build,names,esc)).join('')}</div>`:'';
    }
    const unknownKeys=[...new Set(unknown.flatMap(p=>p.keys))];
    const manualActions=[];
    const unresolved=pairs.flatMap(p=>p.rules.filter(r=>r.status==='unknown'));
    for(const [k,rows] of Object.entries(build)) rows.forEach((row,i)=>{
        const values=row.manual?.values;
        if(!values) return;
        const editable=field=>Object.hasOwn(values,field) || (k==='ram' && field==='capacity' && values.moduleGB==null);
        if(unresolved.some(rule=>rule.values.some(v=>v.entryId===row.entryId && v.value==null && editable(v.field)))) {
            manualActions.push(`<button class="text-action" data-action="edit-owned" data-key="${esc(k)}" data-i="${i}" aria-label="Edit Spesifikasi ${esc(row.name)}">Edit Spesifikasi · ${esc(row.name)}</button>`);
        }
    });
    let incomplete='';
    if(unknown.length) {
        const missing=new Set(unknown.flatMap(p=>p.rules.filter(r=>r.status==='unknown').flatMap(r=>r.values.filter(v=>v.value==null).map(v=>v.entryId))));
        const sources=unknownKeys.filter(k=>build[k].some(row=>missing.has(row.entryId))).map(k=>names[k]);
        const explanation=unknown.length===1 && sources.length?`Spesifikasi ${sources.join(' dan ')} belum lengkap.`:'';
        incomplete=`<div class="relation-note"><h4>Belum dapat dipastikan</h4><p>${esc(unknown.map(p=>p.title).join(' · '))}</p>${explanation?`<p>${esc(explanation)}</p>`:''}</div>`;
    }
    const success=passed.length?`<div class="relation-note passed"><h4>Kompatibel</h4><p>${esc(passed.map(p=>p.title).join(' · '))}</p></div>`:'';
    const unpaired=isolated.length&&pairs.length?`<p>${esc(isolated.map(k=>names[k]).join(', '))} belum memiliki pasangan untuk diperiksa.</p>`:'';
    const hardware=`<section id="hardware-results">${banner}${notices(conflicts,'conflict')}${notices(warnings,'warning')}${incomplete}${success}${unpaired}</section>`;
    let power='';
    const powerPair=pairs.find(p=>p.rules.some(r=>r.id==='power.capacity'));
    if(powerPair) {
        const p=analysis.power,capacity=powerPair.rules.find(r=>r.id==='power.capacity');
        const warn=powerPair.rules.some(r=>['power.capacity','power.vendor'].includes(r.id)&&r.status==='warning');
        const enough=capacity.status==='passed' && p.complete && !warn;
        const conclusion=warn?'Power Supply mungkin tidak mencukupi.':enough?'Daya mencukupi berdasarkan estimasi.':'Kebutuhan daya belum dapat dipastikan.';
        const connectorsUnknown=powerPair.rules.some(r=>['power.atx','power.eps','power.gpu','power.sata'].includes(r.id) && r.status==='unknown');
        const note=p.complete?`Estimasi sistem ${p.subtotal} W${p.rated!=null?`, kapasitas PSU ${p.rated} W`:''}.`:
            warn?'': 'Data konsumsi komponen belum lengkap untuk memperkirakan daya total.';
        power=`<section id="power-results"><h4>Daya rakitan</h4><strong class="result-line">${conclusion}</strong>${note?`<p>${esc(note)}</p>`:''}${enough && connectorsUnknown?'<p>Kecocokan konektor PSU masih perlu dipastikan.</p>':''}</section>`;
    }
    let gaming='';
    if(build.cpu.length && build.gpu.length) {
        const g=analysis.gaming[resolution];
        const selector=['1080p','1440p','4K'].map(v=>`<option${v===resolution?' selected':''}>${v}</option>`).join('');
        const advice=g?.classification==='Potensi GPU Bottleneck'?'Coba turunkan pengaturan grafis sebelum mempertimbangkan upgrade GPU.':g?.classification==='Potensi CPU Bottleneck'?'Pertimbangkan processor yang lebih sesuai jika performa game belum memenuhi kebutuhanmu.':'';
        const text=g?`${g.game} (${g.settings}, ${resolution}). ${g.explanation} ${advice}`:'Belum ada pengujian yang sesuai untuk CPU, GPU, dan resolusi ini.';
        gaming=`<section id="gaming-results"><div class="report-heading"><h4>Performa gaming</h4><label>Resolusi <select id="gaming-resolution">${selector}</select></label></div><strong class="result-line">${esc(g?.classification||'Data Belum Cukup')}</strong><p>${esc(text)}</p>${g?`<p class="evidence">${conflicts.length?'Estimasi ini berlaku setelah konflik diperbaiki. ':''}Hasil dapat berbeda di game lain. <a href="${esc(g.source)}" target="_blank" rel="noopener">Lihat pengujian</a></p>`:''}</section>`;
    }
    const offers=analysis.recommendations.length?'<button class="outline" data-action="report-offers">Lihat pilihan pengganti</button>':'';
    const rec=offers||manualActions.length?`<section id="recommendations"><h4>Langkah berikutnya</h4><div class="relation-actions">${offers}${manualActions.join('')}</div></section>`:'';
    return hardware+power+gaming+rec;
}