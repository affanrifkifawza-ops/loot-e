'use strict';

const checkerSpecs = (() => {
    const filters = {
        cpu: ['brand','socket','cpuModel'], board: ['brand','socket','chipset','ddr','form'],
        gpu: ['maker','brand','chip','vram'], ram: ['ddr','capacity','speed','kit'],
        cooler: ['cooling','sockets','height','radiator'], psu: ['brand','watts','efficiency','cabling'],
        storage: ['drive','bus','capacity','form'], case: ['forms','gpuClearance','coolerClearance']
    };
    const details = {
        cpu: ['socket','cores','threads','power'], board: ['socket','chipset','ddr','form','slots','capacity'],
        gpu: ['chip','vram','gpuPower','length','connector'], ram: ['ddr','speed','kit','capacity'],
        cooler: ['cooling','sockets','height','radiator'], psu: ['watts','efficiency','cabling'],
        storage: ['drive','bus','form','capacity'], case: ['forms','gpuClearance','coolerClearance']
    };
    const labels = {brand:'Merek',socket:'Socket',cpuModel:'Model',chipset:'Chipset',ddr:'Generasi DDR',
        form:'Form factor',maker:'Produsen GPU',chip:'Chip GPU',vram:'VRAM',capacity:'Kapasitas',speed:'Kecepatan',
        kit:'Susunan memori',cooling:'Jenis pendingin',sockets:'Dukungan socket',height:'Tinggi',radiator:'Radiator',
        watts:'Daya PSU',efficiency:'Sertifikasi',cabling:'Kabel',drive:'Jenis drive',bus:'Antarmuka',
        forms:'Dukungan motherboard',gpuClearance:'Batas panjang GPU',coolerClearance:'Batas tinggi cooler',
        cores:'Core',threads:'Thread',power:'Daya',slots:'Slot DIMM',gpuPower:'Daya GPU',length:'Panjang',connector:'Konektor'};
    function values(m, key) {
        if (key === 'kit' && m.sticks && m.capacity) {
            return [(m.sticks === 1 ? 'Modul' : 'Kit') + ' ' + m.sticks + ' × ' + m.capacity/m.sticks + ' GB'];
        }
        const v = m[key];
        if (v == null) return [];
        if (Array.isArray(v)) return v;
        const units = {capacity:'GB',vram:'GB',speed:'MT/s',height:'mm',radiator:'mm',watts:'W',
            length:'mm',gpuClearance:'mm',coolerClearance:'mm',power:'W'};
        return [v + (units[key] ? ' ' + units[key] : '')];
    }
    function description(m) {
        return details[m.category].flatMap(key => {
            const val = values(m,key).join(' / ');
            if (!val) return [];
            switch (key) {
                case 'cores': return val + ' core';
                case 'threads': return val + ' thread';
                case 'slots': return val + ' slot';
                case 'power': return (m.powerBasis || 'Daya') + ' ' + val;
                case 'vram': return 'VRAM ' + val;
                case 'height': case 'radiator': case 'gpuClearance': case 'coolerClearance':
                    return labels[key] + ' ' + val;
                default: return val;
            }
        }).join(' · ') || 'Spesifikasi belum diketahui';
    }
    function mount(m) {
        if (m.form?.startsWith('M.2')) return 'm2';
        if (m.form === '2,5 inci') return 'sata25';
        if (m.form === '3,5 inci') return 'sata35';
        return null;
    }
    return {filters, labels, values, description, mount};
})();