<?php
$icons = [
'cpu'=>'<rect x="5" y="5" width="14" height="14" rx="2"/><path d="M9 2v3m6-3v3M9 19v3m6-3v3M2 9h3m-3 6h3m14-6h3m-3 6h3"/><rect x="9" y="9" width="6" height="6"/>',
'board'=>'<rect x="4" y="2.5" width="16" height="19" rx="1.6"/><rect x="7" y="6" width="5" height="5"/><path d="M15 6v7m2-7v7M7 16h10M7 18.5h6"/>',
'gpu'=>'<path d="M2 5v13m1-11h18v10H3m3 0v2h6v-2"/><circle cx="8" cy="12" r="2.6"/><circle cx="16" cy="12" r="2.6"/>',
'ram'=>'<path d="M2 7h20v9H2zM5 16v2m3-2v2m3-2v2m4-2v2m3-2v2M6 10v3m4-3v3m4-3v3m4-3v3"/>',
'cooler'=>'<rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="12" cy="12" r="6.5"/><path d="M12 6c3 3 2 4 0 6m6 0c-3 3-4 2-6 0m0 6c-3-3-2-4 0-6m-6 0c3-3 4-2 6 0"/>',
'psu'=>'<rect x="2.5" y="5" width="19" height="14" rx="1.5"/><circle cx="9" cy="12" r="4"/><path d="M16 9h3v3h-3zm0 6h3"/>',
'storage'=>'<path d="m5 4-2 12v4h18v-4L19 4zM3 16h18m-5 2h2"/><circle cx="12" cy="10" r="2.5"/>',
'case'=>'<rect x="6" y="2.5" width="12" height="18" rx="1"/><path d="M8 21v1m8-1v1M9 6h6m-6 3h6m-6 7h6"/>',
'cart'=>'<path d="M2 3h2l2.2 12h12.6l2-8H5"/><circle cx="8" cy="19" r="1"/><circle cx="18" cy="19" r="1"/>',
'reset'=>'<path d="M3 10a9 9 0 1 1 2 8M3 4v6h6"/>',
'arrow'=>'<path d="M4 12h15m-6-6 6 6-6 6"/>',
'chevron'=>'<path d="m7 10 5 5 5-5"/>',
'plus'=>'<path d="M12 5v14M5 12h14"/>',
'power'=>'<path d="m14 2-10 12h7l-1 8 10-13h-8z"/>',
'check'=>'<path d="m12 2 8 3v6c0 5-4 9-8 11-4-2-8-6-8-11V5z"/><path d="m8 12 3 3 5-6"/>',
'close'=>'<path d="m6 6 12 12M18 6 6 18"/>'
];
function checkerIcon(string $id): string {
    return '<svg class="icon" aria-hidden="true" width="20" height="20" viewBox="0 0 24 24"><use href="#ico-'.$id.'"/></svg>';
}
?>
<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" width="0" height="0" style="position:absolute"><defs>
<?php foreach ($icons as $id=>$paths): ?><g id="ico-<?= $id ?>" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><?= $paths ?></g><?php endforeach; ?>
</defs></svg>
