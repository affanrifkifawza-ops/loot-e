(() => {
    'use strict';
    const $ = selector => document.querySelector(selector);
    const data = JSON.parse($('#catalog-data').textContent);
    const categoryRoutes=JSON.parse($('#category-routes').textContent);
    const scope = $('.checker').dataset.storageScope;
    const storageKey = 'loot-e.pc-checker.v1' + (scope ? '.' + scope : '');
    const names = Object.fromEntries([...document.querySelectorAll('.part')].map(part =>
        [part.dataset.category, part.querySelector('.part-name').firstChild.textContent]));
    const blank = () => Object.fromEntries(Object.keys(names).map(key => [key, []]));
    const multiple = key => key === 'ram' || key === 'storage';
    const esc = value => String(value).replace(/[&<>"']/g, char => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
    const rp = value => 'Rp' + new Intl.NumberFormat('id-ID').format(value);
    const icon = name => '<svg class="icon" aria-hidden="true" viewBox="0 0 24 24"><use href="#ico-' + name + '"/></svg>';
    const sourceName = {owned:'Milik sendiri', cart:'Dari keranjang'};
    const statusName = {unknown:'Data belum cukup', conflict:'Ada konflik RAM', match:'RAM cocok dengan acuan'};
    let build = blank();
    let result = null;
    let active = null;
    let showReport = false;
    let resolution='1080p';
    const pickerSource = 'cart';
    let unresolved=[];
    let replaceIndex = null;
    let busy = false;
    const dialog = $('#picker');
    function offerModel(listing) {
        if (!listing) return null;
        return listing.model ? data.hardware[listing.model] : {...listing.specs,name:listing.name,category:listing.category};
    }
    function model(row) {
        return row.specs || (row.source === 'owned' ? data.hardware[row.id] : offerModel(data.listings[row.id]));
    }
    function missingPhoto(category) {
        return '<span class="thumb no-photo" aria-label="Foto belum tersedia">' + icon(category) + '<small>Tanpa foto</small></span>';
    }
    $('.checker').addEventListener('error',event=>{
        const img=event.target;
        if (img.matches?.('img.thumb[data-category]') && Object.hasOwn(names,img.dataset.category))
            img.outerHTML=missingPhoto(img.dataset.category);
    },true);
    function thumbnail(m, listing) {
        const image = listing?.image || (m.style ? 'pc-checker/assets/ram.svg#' + m.style : null);
        if (image) {
            const photo = !image.startsWith('pc-checker/assets/ram.svg');
            return '<img class="thumb" data-category="' + esc(m.category) + '" width="76" height="52" alt="' + (photo ? 'Foto ' : 'Ilustrasi ') + esc(m.name) + '" src="' + esc(image) + '">';
        }
        return missingPhoto(m.category);
    }
    function price(row) {
        if (row.source === 'owned') return 'Rp0';
        const value = data.listings[row.id].price;
        return value == null ? 'Harga belum tersedia' : rp(row.qty * value);
    }
    function notify(message = '') { $('#notice').textContent = message; }
    let ownedChanged=null;
    let restoreOpener=()=>null;
    function rememberOpener(button) {
        const scope=button.closest('.part, #report, .cart-summary') || document;
        const selector=button.id?'#'+CSS.escape(button.id):['action','key','i','id'].filter(k=>button.dataset[k]!=null)
            .map(k=>'[data-'+k+'="'+CSS.escape(button.dataset[k])+'"]').join('');
        const index=selector?[...scope.querySelectorAll(selector)].indexOf(button):-1;
        restoreOpener=()=>button.isConnected && !button.disabled?button:selector && scope.querySelectorAll(selector)[index];
    }
    function dismissPicker() {
        dialog.close();
        ownedChanged=null;
        const target=restoreOpener() || $('#toggle-'+active);
        target?.focus({preventScroll:true});
    }
    function requestDismiss() {
        if (busy || !dialog.open) return;
        if (!ownedChanged?.()) {dismissPicker();return;}
        if ($('.discard-dialog[open]')) return;
        const confirm=$('#discard-template').content.firstElementChild.cloneNode(true);
        dialog.after(confirm);
        confirm.addEventListener('close',()=>{
            const discard=confirm.returnValue==='discard';
            confirm.remove();
            if (discard) dismissPicker();
        },{once:true});
        confirm.showModal();
    }
    function outside(event) {
        const box=dialog.getBoundingClientRect();
        return event.target===dialog && (event.clientX<box.left || event.clientX>=box.right ||
            event.clientY<box.top || event.clientY>=box.bottom);
    }
    let backdropStart=null,backdropEnd=false;
    dialog.addEventListener('pointerdown',event=>{
        backdropEnd=false;
        backdropStart=event.isPrimary && event.button===0 && outside(event)?{id:event.pointerId,x:event.clientX,y:event.clientY}:null;
    });
    dialog.addEventListener('pointermove',event=>{
        if (backdropStart && Math.hypot(event.clientX-backdropStart.x,event.clientY-backdropStart.y)>6) backdropStart=null;
    });
    dialog.addEventListener('pointerup',event=>{
        backdropEnd=backdropStart?.id===event.pointerId && outside(event);
        backdropStart=null;
    });
    dialog.addEventListener('pointercancel',()=>{backdropStart=null;backdropEnd=false;});
    dialog.addEventListener('click',event=>{
        if (backdropEnd && outside(event)) requestDismiss();
        backdropEnd=false;
    });
    function openDialog(title, html) {
        ownedChanged=null;
        backdropStart=null;
        backdropEnd=false;
        $('#picker-title').textContent = title;
        $('#dialog-body').innerHTML = html;
        $('#dialog-body').scrollTop=0;
        if (!dialog.open) {
            const root=document.documentElement;
            root.classList.toggle('picker-reserves-gutter',window.innerWidth>root.clientWidth);
            dialog.showModal();
        }
    }
    function limit(row, rows = build[model(row).category]) {
        if (row.source === 'owned') return 99;
        return Math.min(99,data.cart[row.id] || 0,data.listings[row.id]?.stock ?? 99);
    }
    async function readResponse(response) {
        if(response.status===401 || response.status===409){
            location.replace(response.status===401?'login.php?redirect=pc-checker.php':'pc-checker.php');
            throw Error('Sesi berubah. Memuat ulang halaman.');
        }
        try {
            const body=await response.json();
            if (body && typeof body==='object' && !Array.isArray(body)) return body;
        } catch { /* Report the same recovery action for an unreadable response. */ }
        throw Error('Respons server tidak dapat dibaca. Silakan coba kembali.');
    }
    async function evaluate(next) {
        const response = await fetch('pc-checker/check.php', {method:'POST', headers:{'Content-Type':'application/json','X-Checker-Scope':scope}, body:JSON.stringify(next)});
        const report = await readResponse(response);
        if (!response.ok) throw Error(report.error || 'Pemeriksaan gagal.');
        if (!report.analysis?.power || !report.cart ||
            !Object.keys(names).every(key=>Array.isArray(report.build?.[key]))) {
            throw Error('Hasil pemeriksaan belum lengkap. Silakan coba kembali.');
        }
        return report;
    }
    async function commit(next, {close = false, reset = false, restore = false} = {}) {
        if (busy) return false;
        busy = true;
        try {
            const checked = await evaluate(next);
            build = checked.build;
            result = checked;
            data.cart = checked.cart;
            if (reset) {
                unresolved=[];
                active=null;
                previewCategory=null;
                showReport=false;
            }
            notify();
            if (!restore) {
                try {
                    if (reset) localStorage.removeItem(storageKey);
                    else localStorage.setItem(storageKey, JSON.stringify({version:4, build, unresolved}));
                } catch { notify('Penyimpanan browser tidak tersedia. Rakitan aktif selama halaman terbuka.'); }
            }
            if (close && dialog.open) dialog.close();
            render();
            if (close) {
                const target = active && $('#content-' + active + ' [data-action="replace"]');
                (reset ? $('#import') : (restoreOpener() || target || $('#toggle-' + active)))?.focus({preventScroll:true});
            }
            return true;
        } catch (error) {
            const message = error instanceof TypeError ? 'Koneksi ke pemeriksa terputus. Coba kembali.' : error.message;
            notify(message);
            if (dialog.open) {
                let feedback = dialog.querySelector('[role=alert]');
                if (!feedback) { feedback = document.createElement('p'); feedback.setAttribute('role','alert'); $('#dialog-body').append(feedback); }
                feedback.textContent = message;
            }
            return false;
        } finally { busy = false; }
    }
    let previewCategory=null;
    const hoverPointer=window.matchMedia('(hover:hover) and (pointer:fine)');
    for (const header of document.querySelectorAll('.toggle')) {
        header.addEventListener('pointermove',event=>{
            const key=header.closest('.part').dataset.category;
            if (event.pointerType==='touch' || !hoverPointer.matches || previewCategory===key) return;
            previewCategory=key;
            draw();
        });
        header.addEventListener('pointerleave',()=>{
            if (previewCategory===null) return;
            previewCategory=null;
            draw();
        });
    }
    function draw() {
        const highlighted=previewCategory ?? active;
        const mounts = new Set(build.storage.map(row => checkerSpecs.mount(model(row))).filter(Boolean));
        const unspecifiedDrive = mounts.has(null) || build.storage.some(row=>!checkerSpecs.mount(model(row)));
        if (unspecifiedDrive) mounts.add('m2');
        let anchor = null;
        for (const group of document.querySelectorAll('[data-layer]')) {
            const {layer, drive} = group.dataset;
            const selected = drive ? mounts.has(drive) : build[layer].length > 0;
            const visible = !drive || selected || (drive === 'm2' && !build.storage.length);
            if (drive) group.style.display = visible ? '' : 'none';
            group.classList.toggle('is-selected', selected);
            group.classList.toggle('is-active', visible && highlighted === layer);
            if (visible && highlighted === layer && !anchor) anchor = group.dataset.anchor;
        }
        const count = build.ram.length ? result?.sticks || 1 : 2;
        document.querySelectorAll('#pc-drawing [data-stick]').forEach(stick => {
            stick.style.display = Number(stick.dataset.stick) < Math.min(4,count) ? '' : 'none';
        });
        const caption = ['Ilustrasi posisi komponen'];
        if (unspecifiedDrive) caption.push('Posisi drive belum diketahui');
        if (result?.sticks > 4) caption.push('4 dari ' + result.sticks + ' modul RAM ditampilkan');
        if (result?.driveCount > mounts.size) caption.push(mounts.size + ' posisi untuk ' + result.driveCount + ' drive');
        $('.visual figcaption').textContent = caption.join(' · ');
        $('#pc-callout').style.display = anchor ? '' : 'none';
        if (anchor) {
            const [x,y] = anchor.split(' ');
            $('#leader').setAttribute('d','M400 39h-26L' + x + ' ' + y);
            $('#leader-dot').setAttribute('cx',x);
            $('#leader-dot').setAttribute('cy',y);
            $('#leader-label').textContent = names[highlighted];
        }
    }
    function memoryCheckSummary() {
        if (!build.ram.length) return '';
        const countText = result.knownSize ? result.sticks + ' modul · ' + result.capacity + ' GB total' : 'Jumlah modul atau kapasitas belum diketahui';
        return '<div class="inline-check"><strong>' + esc(countText) + '</strong>' + (result.sticks > 4 ? 'Ilustrasi menampilkan empat modul pertama.' : !result.knownSize ? 'Jumlah modul pada ilustrasi bersifat indikatif.' : '') +
            (!build.board.length ? '<button class="text-action" data-action="board">Pilih motherboard</button>' : '') + '</div>';
    }
    function selectedRow(row, i) {
        const m = model(row);
        const listing = row.source === 'owned' ? null : data.listings[row.id];
        const amount = multiple(active) ? '<span class="stepper"><button aria-label="Kurangi jumlah ' + names[active] +
            '" data-action="minus" data-i="' + i + '"' + (row.qty === 1 ? ' disabled' : '') +
            '>−</button><output>' + row.qty + '</output><button aria-label="Tambah jumlah ' + names[active] +
            '" data-action="plus" data-i="' + i + '"' + (row.qty >= limit(row) ? ' disabled' : '') + '>+</button></span>' : '';
        return '<div class="component-line"><div class="item">' + (row.source==='owned'?'<span class="thumb no-photo">'+icon(active)+'</span>':thumbnail(m,listing)) +
            '<div class="item-info"><strong>' + esc(m.name) + '</strong><div class="item-meta">' + esc(checkerSpecs.description(m)) +
            '<br>' + sourceName[row.source] + (row.manual?' · Input manual':'') + (listing ? ' · ' + esc(listing.seller) : '') + '</div></div><b>' + price(row) +
            '</b></div><div class="item-actions">' + amount + (row.source==='owned'?'<button class="text-action" data-action="edit-owned" data-i="'+i+'">Edit Spesifikasi</button>':'') + '<button class="text-action" data-action="replace" data-i="' +
            i + '">Ganti</button><button class="text-action" data-action="remove" data-i="' + i + '">Hapus</button></div></div>';
    }
    function panel(key) {
        const rows = build[key];
        let html = rows.map(selectedRow).join('');
        let actions = '';
        actions += '<button class="secondary" data-action="pick-cart">' + icon('plus') + 'Pilih dari Keranjang</button>';
        actions += '<button class="outline" data-action="owned">Gunakan '+(key==='gpu'?'GPU':names[key])+' sendiri</button>';
        if (actions) html += '<div class="actions">' + actions + '</div>';
        if (key === 'ram') html += memoryCheckSummary();
        if (key === 'storage' && rows.length) {
            html += '<div class="inline-check"><strong>' + result.driveCount + ' drive · ' +
                (result.knownDriveCapacity ? result.driveCapacity.toLocaleString('id-ID') + ' GB total' : 'Kapasitas belum lengkap') +
                '</strong>Ilustrasi menampilkan satu drive per bentuk fisik.</div>';
        }
        return html;
    }
    function buttonMark(part,count) {
        const btn=part.querySelector('.toggle-action');
        if(count) btn.textContent=count+' konflik';
        part.dataset.conflict=String(Boolean(count));
    }
    function render() {
        const summary=relationshipSummary(result?.analysis,build,names);
        document.querySelectorAll('.part').forEach(part => {
            const key = part.dataset.category;
            const open = key === active;
            const rows = build[key];
            part.querySelector('.toggle').setAttribute('aria-expanded', String(open));
            const detail = part.querySelector('.part-body');
            part.querySelector('.part-reveal').inert = !open;
            part.querySelector('.selected-name').textContent = open ? '' : rows.map(row =>
                (multiple(key) ? row.qty + ' × ' : '') + model(row).name + ' · ' + sourceName[row.source]).join(', ');
            part.querySelector('.toggle-action').textContent = open ? '' : rows.length ? 'Kelola' : 'Pilih komponen';
            const conflicts=summary.pairs.filter(p=>p.status==='conflict' && p.rules.some(r=>r.status==='conflict' && r.categories.includes(key)));
            buttonMark(part,conflicts.length);
            if (open) detail.innerHTML = panel(key)+conflicts.map(p=>relationshipNotice(p,build,names,esc,true)).join('');
        });
        draw();
        const count = result?.categories || 0;
        $('#reset').disabled = !count && !unresolved.length;
        $('#total').textContent = (result?.unpriced ? 'Subtotal ' : '') + rp(result?.total || 0);
        $('#price-note').hidden = !result?.unpriced;
        $('#price-note').textContent = result?.unpriced ? result.unpriced + ' unit belum memiliki harga' : '';
        $('#summary').textContent = count ? consumerStatus[summary.status] : 'Belum diperiksa';
        $('#summary').dataset.status = result ? summary.status : '';
        $('#progress-label').textContent = count + ' dari 8';
        document.querySelectorAll('#progress-bars i').forEach((bar,i) => bar.classList.toggle('filled',i < count));
        $('.cart-summary').hidden=!showReport;
        renderUnresolved();
        $('#report').hidden = !showReport;
        const power=result?.analysis.power;
        $('#power-summary').textContent=power?.complete?'Estimasi '+power.subtotal+' W':'Belum dapat dipastikan';
        if (showReport && result) $('#report').innerHTML=hardwareReport({analysis:result.analysis,summary,build,names,resolution,esc});
    }
    function entries() {
        return Object.entries(data.listings).filter(([,offer]) => offerModel(offer)?.category === active)
            .map(([id,listing]) => ({id,listing,m:offerModel(listing)}))
            .sort((a,b) => Number(!!b.listing.image) - Number(!!a.listing.image));
    }
    function loadPicker(index = null, recommendedId = null) {
        return cartAction(async () => {
            openDialog('Pilih '+names[active],'<p data-picker-loading role="status">Memuat isi keranjang Loot-E...</p>');
            if (!await freshCart() || !dialog.open) return;
            openPicker(index);
            const search=$('#part-search');
            if (recommendedId && search && data.listings[recommendedId]) {
                search.value=offerModel(data.listings[recommendedId]).name;
                displayChoices();
            }
        });
    }
    function openPicker(index = null) {
        replaceIndex = index;
        const sources='<div class="sources"><button data-action="owned-instead">Gunakan '+esc(names[active])+' sendiri</button></div>';
        const name=esc(names[active]);
        const destination=categoryRoutes[active] || 'search.php?q='+encodeURIComponent(names[active]);
        const title=(index !== null || (!multiple(active) && build[active].length) ? 'Ganti ' : 'Pilih ') + names[active];
        if (!entries().length) {
            openDialog(title,sources+'<section class="picker-empty">'+icon('cart')+'<h3>Belum ada '+name+' di keranjang</h3>'+
                '<p>Tambahkan '+name+' dari katalog Loot-E ke keranjang untuk memeriksa kompatibilitasnya dengan rakitanmu.</p>'+
                '<a class="primary" href="'+esc(destination)+'">Cari '+name+' di Loot-E</a></section>');
            return;
        }
        openDialog(title,
            '<div class="picker-controls">'+sources + '<label class="field search-field">Cari ' + names[active] +
            '<input type="search" id="part-search" placeholder="Nama, spesifikasi, atau penjual" autocomplete="off"></label>' +
            '<div id="filters" class="filter-grid"></div><div class="result-heading"><span id="result-count" role="status"></span>' +
            '<small id="demo-note"></small></div></div><div id="choices" aria-label="Daftar komponen" role="region" tabindex="0"></div>');
        updateFilters();
        $('#part-search').focus();
    }
    function updateFilters() {
        const list = entries();
        const fields = [];
        for (const key of checkerSpecs.filters[active]) {
            const options = [...new Set(list.flatMap(({m}) => checkerSpecs.values(m,key)))].sort((a,b) =>
                a.localeCompare(b,'id',{numeric:true}));
            if (options.length) fields.push('<label class="field">' + checkerSpecs.labels[key] + '<select data-filter="' + key +
                '"><option value="">Semua</option>' + options.map(v => '<option>' + esc(v) + '</option>').join('') + '</select></label>');
        }
        $('#filters').innerHTML = fields.join('');
        $('#demo-note').textContent = 'Tambah jumlah di keranjang Loot-E jika diperlukan.';
        displayChoices();
    }
    function availableRows() { return build[active].filter((_,i) => i !== replaceIndex); }
    function displayChoices() {
        const query = $('#part-search').value.toLocaleLowerCase('id').trim();
        const filters = [...dialog.querySelectorAll('[data-filter]')].filter(el => el.value);
        const rows = availableRows();
        const choices = [];
        for (const {id,m,listing} of entries()) {
            const detail = checkerSpecs.description(m);
            if (filters.some(f => !checkerSpecs.values(m,f.dataset.filter).includes(f.value))) continue;
            if (![m.name,m.brand,detail,listing?.seller,listing?.condition].join(' ').toLocaleLowerCase('id').includes(query)) continue;
            const selected = multiple(active) ? rows.find(r => r.id === id && r.source === pickerSource)?.qty || 0 : 0;
            const available = limit({source:pickerSource,id},rows) - selected;
            const offer = listing ? '<div class="item-meta">' + esc(listing.condition) + ' · ' + esc(listing.seller) +
                (listing.stock == null ? '' : ' · Stok ' + esc(listing.stock)) + ' · '+esc(data.cart[id])+' unit di keranjang</div>' : '';
            const installed=build[active].some(row=>row.id===id && row.source===pickerSource);
            choices.push('<div class="item choice"'+(installed?' data-installed':'')+'>' + thumbnail(m,listing) + '<div class="item-info"><strong>' + esc(m.name) +
                '</strong>'+(installed?'<span class="installed-note">Dalam rakitan</span>':'')+'<div class="item-meta">' + esc(detail) + '</div>' + offer + '</div><div class="choice-control"><b>' +
                price({source:pickerSource,id,qty:1}) + '</b><button class="outline" data-action="choose" data-id="' + esc(id) +
                '" aria-label="Gunakan ' + esc(m.name + (listing ? ' dari ' + listing.seller : '')) + '"' +
                (available < 1 ? ' disabled' : '') + '>' + (available < 1 ? 'Batas jumlah' : 'Gunakan') + '</button></div></div>');
        }
        $('#result-count').textContent = choices.length + ' produk';
        $('#choices').innerHTML = choices.join('') || '<p class="no-results">Tidak ada produk yang sesuai dengan pencarianmu. Ubah pencarian atau filter.</p>';
    }
    function choose(id, confirmed=false) {
        const old=build[active][0];
        if (!multiple(active) && old && (old.source!=='cart' || old.id!==id) && !confirmed) {
            openDialog('Ganti '+names[active]+'?', '<p>'+esc(model(old).name)+' → '+esc(offerModel(data.listings[id]).name)+'</p><div class="dialog-buttons"><button class="outline" data-action="close">Batal</button><button class="primary" data-action="confirm-choice" data-id="'+esc(id)+'">Ganti komponen</button></div>');
            return;
        }
        const next = structuredClone(build);
        const row = {source:pickerSource,id,qty:1};
        let adjusted = false;
        if (multiple(active)) {
            const rows = next[active];
            const original = replaceIndex === null ? 1 : rows.splice(replaceIndex,1)[0].qty;
            const existing = rows.find(r => r.source === pickerSource && r.id === id);
            row.qty = Math.min(original, limit(row,rows) - (existing?.qty || 0));
            if (row.qty < 1) return;
            adjusted = row.qty < original;
            if (existing) existing.qty += row.qty;
            else rows.splice(replaceIndex ?? rows.length,0,row);
        } else {
            next[active] = [row];
        }
        commit(next,{close:true}).then(ok => {
            if (ok && adjusted) notify('Jumlah pengganti disesuaikan dengan unit yang tersedia.');
        });
    }
    async function freshCart(){
        const res=await fetch('pc-checker/cart-action.php',{method:'POST',headers:{'Content-Type':'application/json','X-Checker-Scope':scope},body:JSON.stringify({action:'read'})});
        const payload=await readResponse(res);
        if(!res.ok || !payload.cart || !payload.listings) throw Error('Keranjang belum dapat dimuat.');
        if(JSON.stringify(data.listings)!==JSON.stringify(payload.listings) || JSON.stringify(data.cart)!==JSON.stringify(payload.cart)){
            location.reload();return false;
        }
        return true;
    }
    function renderUnresolved(){
        const box=$('#unresolved');box.hidden=!unresolved.length;
        box.innerHTML=unresolved.length?'<h3>Pilihan yang perlu diperiksa</h3><p>Item atau jumlah ini belum tersedia untuk rakitan. Perbarui keranjang lalu muat ulang, atau hapus pilihan ini dan pilih penggantinya.</p>'+unresolved.map(({key,row},i)=>
            '<div>'+esc(names[key])+' · '+esc(row.name||row.id)+' × '+esc(row.qty)+' <button class="text-action" data-action="dismiss-unresolved" data-i="'+i+'">Hapus pilihan</button></div>').join(''):'';
    }
    async function openCart() {
        openDialog('Impor dari keranjang','<p role="status">Memuat isi keranjang Loot-E…</p>');
        if (!await freshCart()) return;
        const lines=Object.entries(data.cart).filter(([id,qty])=>qty>0 && names[offerModel(data.listings[id])?.category]).map(([id,max])=>{
            const listing=data.listings[id],m=offerModel(listing), key=m.category;
            const ceiling=multiple(key)?Math.min(max,limit({id,source:'cart'})):Math.min(1,max,listing.stock??1);
            return '<div class="cart-line"><input type="checkbox" id="cart-'+esc(id)+'" value="'+esc(id)+'" '+(ceiling<1?'disabled':'')+'>'+
                thumbnail(m,listing)+'<label for="cart-'+esc(id)+'"><b>'+esc(m.name)+'</b><small>'+names[key]+' · '+esc(listing.seller)+' · '+price({source:'cart',id,qty:1})+' · '+max+' unit di keranjang</small></label>'+
                '<input type="number" aria-label="Jumlah '+esc(m.name)+'" min="1" max="'+ceiling+'" value="'+Math.min(ceiling,max)+'" '+(ceiling<1?'disabled':'')+'></div>';
        });
        openDialog('Impor dari keranjang','<p class="hint">Pilih produk dari keranjang Loot-E. Untuk kategori tunggal, pilih satu produk.</p><div class="cart-options">'+(lines.join('') || '<p>Belum ada komponen yang dapat diimpor dari keranjang.</p>')+'</div>'+
            '<div class="dialog-buttons"><button class="outline" data-action="close">Batal</button><button class="primary" data-action="import-confirm" disabled>Masukkan ke rakitan</button></div>');
    }
    let pendingImport=null;
    function importComponents() {
        const next=structuredClone(build), replacements=[], seen=new Set();
        let first=null;
        for(const line of dialog.querySelectorAll('.cart-line:has(:checked)')) {
            const id=line.querySelector(':checked').value, qtyInput=line.querySelector('[type=number]');
            if (!qtyInput.value || !qtyInput.reportValidity()) {qtyInput.focus();return;}
            const qty=Number(qtyInput.value), m=offerModel(data.listings[id]), key=m.category;
            const row={source:'cart',id,qty};
            first??=key;
            if (!multiple(key)) {
                if (seen.has(key)) {dialogError('Pilih satu '+names[key]+' untuk rakitan.');return;}
                seen.add(key);
                if(next[key].length && (next[key][0].id!==id || next[key][0].source!=='cart')) replacements.push(model(next[key][0]).name+' → '+m.name);
                next[key]=[row];
            } else {
                const existing=next[key].find(r=>r.source==='cart'&&r.id===id);
                if(existing) existing.qty=qty;else next[key].push(row);
            }
        }
        if (!first) return;
        pendingImport={next,first};
        if (replacements.length) openDialog('Ganti komponen rakitan?', '<ul>'+replacements.map(x=>'<li>'+esc(x)+'</li>').join('')+
            '</ul><div class="dialog-buttons"><button class="outline" data-action="close">Batal</button><button class="primary" data-action="import-replace">Ganti dan impor</button></div>');
        else applyImport();
    }
    function applyImport() {if(pendingImport){active=pendingImport.first;commit(pendingImport.next,{close:true});pendingImport=null;}}
    function dialogError(message) {
        if (!dialog.open) {notify(message);return;}
        dialog.querySelector('[data-picker-loading]')?.remove();
        let el=dialog.querySelector('[role=alert]');
        if (!el){el=document.createElement('p');el.setAttribute('role','alert');$('#dialog-body').append(el);}
        el.textContent=message;
    }
    async function cartAction(fn) {
        busy=true;
        try { await fn(); } catch(e){dialogError(e.message);} finally {busy=false;}
    }
    $('.checker').addEventListener('click', event => {
        const region = event.target.closest('#pc-drawing [data-layer], #chassis-frame');
        if (region && !busy) {
            active = region.dataset.layer || 'case';
            render();
            return;
        }
        const button = event.target.closest('button');
        if (!button || button.disabled || busy) return;
        if (!dialog.open) rememberOpener(button);
        if (button.matches('.toggle')) {
            previewCategory=null;
            const key = button.closest('.part').dataset.category;
            active = active === key ? null : key;
            render();
            return;
        }
        const i = Number(button.dataset.i);
        switch (button.dataset.action || button.id) {
            case 'pick-cart': loadPicker(); break;
            case 'confirm-choice': choose(button.dataset.id,true); break;
            case 'refresh-cart': location.reload();break;
            case 'dismiss-unresolved': {const [removed]=unresolved.splice(i,1);commit(build).then(ok=>{if(!ok)unresolved.splice(i,0,removed);});break;}
            case 'owned': case 'owned-instead': case 'edit-owned': {
                if(button.dataset.key){active=button.dataset.key;render();}
                const edit=button.dataset.action==='edit-owned';
                const index=edit?i:multiple(active)?(button.dataset.action==='owned-instead' && replaceIndex!==null?replaceIndex:build[active].length):0;
                ownedChanged=openOwnedForm({category:active,title:'Gunakan '+(active==='gpu'?'GPU':names[active])+' Sendiri',row:edit?build[active][i]:null,
                    references:data.hardware,html:esc,open:openDialog,save:row=>{
                        const next=structuredClone(build);next[active][index]=row;commit(next,{close:true});
                    }});
                break;
            }
            case 'choose': choose(button.dataset.id); break;
            case 'replace': loadPicker(i); break;
            case 'plus': case 'minus': case 'remove': {
                const next = structuredClone(build);
                if (button.dataset.action === 'remove') next[active].splice(i,1);
                else next[active][i].qty += button.dataset.action === 'plus' ? 1 : -1;
                commit(next).then(ok => {
                    if (!ok) return;
                    const selector = '[data-action="' + button.dataset.action + '"][data-i="' + i + '"]:not(:disabled)';
                    ($('#content-' + active + ' ' + selector) || $('#content-' + active + ' [data-action=pick-cart]') || $('#toggle-' + active))?.focus({preventScroll:true});
                });
                break;
            }
            case 'board': active = 'board'; render(); $('#content-board [data-action=pick-cart]')?.focus(); break;
            case 'import': cartAction(openCart); break;
            case 'import-replace': applyImport(); break;
            case 'import-confirm': importComponents(); break;
            case 'close': requestDismiss(); break;
            case 'repair': dialog.close(); showReport=true; render(); $('#report').focus(); break;
            case 'report-offers':
                openDialog('Pilihan pengganti di keranjang',replacementOffers(result.analysis.recommendations,data,names,esc,rp));
                break;
            case 'report-replace': {
                active=button.dataset.key;
                render();
                if (build[active].length===1) loadPicker(0);
                else openDialog('Pilih '+names[active]+' yang ingin diganti',build[active].map((row,index)=>
                    '<button class="outline report-entry" data-action="replace" data-i="'+index+'">'+esc(model(row).name)+' · '+esc(sourceName[row.source])+' · '+row.qty+' unit</button>').join(''));
                break;
            }
            case 'recommend': active=button.dataset.key;render();loadPicker(i,button.dataset.id);break;
            case 'summary-link': case 'analyse': showReport = true; render(); $('#report').focus(); break;
            case 'reset': openDialog('Reset rakitan?', '<p>Pilihan komponen dan simpanan rakitan pada browser ini akan dihapus.</p><div class="dialog-buttons"><button class="outline" data-action="close" autofocus>Batal</button><button class="primary" data-action="confirm-reset">Reset rakitan</button></div>'); break;
            case 'confirm-reset': commit(blank(),{close:true,reset:true}); break;
        }
    });
    document.addEventListener('input', event => {
        if (event.target.id === 'part-search') displayChoices();
        if (event.target.matches('.cart-line input')) {
            dialog.querySelector('[role=alert]')?.remove();
            dialog.querySelector('[data-action=import-confirm]').disabled = !dialog.querySelector('.cart-line input:checked');
        }
    });
    document.addEventListener('change', event => {
        if (event.target.id==='gaming-resolution') {resolution=event.target.value;render();$('#gaming-resolution').focus({preventScroll:true});}
        if (event.target.matches('[data-filter]')) displayChoices();
    });
    dialog.addEventListener('cancel',event=>{event.preventDefault();requestDismiss();});
    async function init() {
        render();
        let saved, unreadable=false;
        try { saved = JSON.parse(localStorage.getItem(storageKey)); }
        catch { unreadable=true; }
        const restored=[1,2,3,4].includes(saved?.version) && saved.build;
        if (!restored) {
            await commit(blank(),{restore:true});
            if (saved || unreadable) notify('Simpanan sebelumnya tidak dapat dibaca.');
            return;
        }
        const next=blank();
        const previous=Array.isArray(saved.unresolved)?saved.unresolved:[];
        for (const key of Object.keys(names)) {
            let rows=restored[key] || [];
            if(key==='board' && typeof rows==='string') rows=[{source:'owned',id:rows,qty:1}];
            if(!Array.isArray(rows)) {notify('Format simpanan tidak dikenali.');return;}
            for (const row of [...rows,...previous.filter(x=>x.key===key).map(x=>x.row)]) {
                if(row.source==='owned'){next[key].push(row);continue;}
                const existing=next[key].find(r=>r.source==='cart' && r.id===row.id);
                const same=offerModel(data.listings[row.id])?.category===key;
                const fits=multiple(key) || next[key].length===0;
                const qty=same && fits && ['cart','catalog'].includes(row.source)?Math.max(0,Math.min(row.qty,limit({id:row.id,source:'cart'},[]) - (existing?.qty||0))):0;
                if(qty && existing) existing.qty+=qty;
                else if(qty) next[key].push({source:'cart',id:row.id,qty});
                if(qty<row.qty) unresolved.push({key,row:{...row,qty:row.qty-qty}});
            }
        }
        await commit(next);
    }
    // A tab kept open during logout/account switching must recheck its original session.
    let visibilityCheck=0;
    document.addEventListener('visibilitychange',async ()=>{
        const version=++visibilityCheck;
        document.body.classList.add('checker-session-pending');
        if(document.hidden) return;
        try {
            const response=await fetch('pc-checker/cart-action.php',{method:'POST',headers:{'Content-Type':'application/json','X-Checker-Scope':scope},body:JSON.stringify({action:'read'})});
            if(version!==visibilityCheck) return;
            if(response.status===401 || response.status===409){await readResponse(response);return;}
            if(!response.ok) throw Error('Sesi belum dapat diperiksa.');
            document.body.classList.remove('checker-session-pending');
            document.querySelector('#session-retry').hidden=true;
        } catch {
            if(version===visibilityCheck) document.querySelector('#session-retry').hidden=false;
        }
    });
    window.addEventListener('pageshow',event=>{if(event.persisted) location.reload();});
    init();
})();
