<?php
// Millimetres in the cutaway: x towards the front intake, y down, z from the tray to the open side.
// All visible faces, mounting details, outlines and leader endpoints use the same camera.
$axisX = [0.655, 0.2085];
$axisY = [0, 0.744];
$axisZ = [-0.526, 0.260];
$project = static function (float $x, float $y, float $z) use ($axisX, $axisY, $axisZ): array {
    return [round(176 + $axisX[0]*$x + $axisZ[0]*$z, 2),
            round(9 + $axisX[1]*$x + $axisY[1]*$y + $axisZ[1]*$z, 2)];
};
$plane = static function (string $face, float $x, float $y, float $z) use ($project, $axisX, $axisY, $axisZ): string {
    [$u, $v] = match ($face) {
        'side' => [$axisX, $axisY],
        'top'  => [$axisX, $axisZ],
        'end'  => [[-$axisZ[0], -$axisZ[1]], $axisY],
    };
    return 'matrix(' . implode(' ', [...$u, ...$v, ...$project($x, $y, $z)]) . ')';
};
$polygon = static function (array $corners) use ($project): string {
    return implode(' ', array_map(static fn(array $p) => implode(',', $project(...$p)), $corners));
};
$material = [
    'rail'    => ['url(#pc-rail-top)', 'url(#pc-rail-side)', '#545a5c'],
    'steel'   => ['#e1e3e1', 'url(#pc-cast)', '#757c7e'],
    'graphite'=> ['#676c6e', 'url(#pc-carbon)', '#292e31'],
    'pcb'     => ['#666b63', '#353b38', '#242a27'],
];
// A folded channel or connector has three visible faces: near cheek, intake end and upper flange.
$block = static function ($x, $y, $z, $length, $height, $width, string $finish) use ($polygon, $material): void {
    $r = $x + $length; $b = $y + $height; $n = $z + $width;
    [$top, $side, $end] = $material[$finish];
    ?><polygon fill="<?= $side ?>" points="<?= $polygon([[$x,$y,$n],[$r,$y,$n],[$r,$b,$n],[$x,$b,$n]]) ?>"/>
    <polygon fill="<?= $end ?>" points="<?= $polygon([[$r,$y,$z],[$r,$b,$z],[$r,$b,$n],[$r,$y,$n]]) ?>"/>
    <polygon fill="<?= $top ?>" points="<?= $polygon([[$x,$y,$z],[$r,$y,$z],[$r,$y,$n],[$x,$y,$n]]) ?>"/><?php
};
$anchor = static fn($x, $y, $z) => implode(' ', $project($x, $y, $z));
// The envelope is drawn through the same outer vertices as the solid, including the depth at its ends.
$outline = static function ($x, $y, $z, $length, $height, $width) use ($polygon): void {
    $r = $x + $length; $b = $y + $height; $n = $z + $width;
    ?><polygon class="ghost-edge" points="<?= $polygon([[$x,$y,$z],[$r,$y,$z],[$r,$b,$z],[$r,$b,$n],[$x,$b,$n],[$x,$y,$n]]) ?>"/>
    <polyline class="depth-edge" points="<?= $polygon([[$x,$y,$n],[$r,$y,$n],[$r,$y,$z]]) ?>"/>
    <polyline class="depth-edge" points="<?= $polygon([[$r,$y,$n],[$r,$b,$n]]) ?>"/><?php
};
?>
<svg id="pc-drawing" viewBox="0 0 540 425" role="img" aria-labelledby="pc-svg-title pc-svg-desc" xmlns="http://www.w3.org/2000/svg" stroke-linejoin="round" stroke-linecap="round">
 <title id="pc-svg-title">Interior casing PC dari sisi terbuka</title>
 <desc id="pc-svg-desc">Motherboard terpasang pada baki di dinding dalam. RAM tegak pada soket DIMM, kartu grafis menjorok ke ruang tengah, dan PSU bertumpu di lantai. Garis putus-putus menandai posisi komponen kosong.</desc>
 <defs>
  <linearGradient id="pc-rail-top" x2=".86" y2=".86"><stop stop-color="#f4f3ee"/><stop offset=".42" stop-color="#cbcece"/><stop offset=".82" stop-color="#e2e4e2"/><stop offset="1" stop-color="#adb3b4"/></linearGradient>
  <linearGradient id="pc-rail-side" x1="0" y1="0" x2=".18" y2="1"><stop stop-color="#bbbfc0"/><stop offset=".18" stop-color="#d7d9d7"/><stop offset=".76" stop-color="#a6abac"/><stop offset="1" stop-color="#7c8284"/></linearGradient>
  <linearGradient id="pc-tray" x2=".82" y2="1"><stop stop-color="#646b6c"/><stop offset=".23" stop-color="#8e9595"/><stop offset=".69" stop-color="#a5aaaa"/><stop offset="1" stop-color="#858c8e"/></linearGradient>
  <linearGradient id="pc-rear" x2=".94" y2=".17"><stop stop-color="#aab0b0"/><stop offset=".37" stop-color="#919897"/><stop offset="1" stop-color="#52595b"/></linearGradient>
  <linearGradient id="pc-floor" x2=".4" y2="1"><stop stop-color="#484d4f"/><stop offset=".18" stop-color="#767d7d"/><stop offset=".77" stop-color="#b1b7b7"/><stop offset="1" stop-color="#d6d9d6"/></linearGradient>
  <linearGradient id="pc-seam" x2="0" y2="1"><stop stop-color="#171c1d" stop-opacity=".46"/><stop offset="1" stop-color="#171c1d" stop-opacity="0"/></linearGradient>
  <linearGradient id="pc-bezel" x2=".96" y2=".25"><stop stop-color="#53595b"/><stop offset=".08" stop-color="#2a3033"/><stop offset=".80" stop-color="#414749"/><stop offset="1" stop-color="#202527"/></linearGradient>
  <linearGradient id="pc-screen" x2=".9" y2=".94"><stop stop-color="#474d50"/><stop offset=".35" stop-color="#252b2e"/><stop offset="1" stop-color="#373c3e"/></linearGradient>
  <linearGradient id="pc-carbon" x2=".3" y2="1"><stop stop-color="#54595a"/><stop offset=".45" stop-color="#3b4042"/><stop offset="1" stop-color="#262b2d"/></linearGradient>
  <linearGradient id="pc-cast" x2=".72" y2=".9"><stop stop-color="#e8e9e5"/><stop offset=".35" stop-color="#a1a7a7"/><stop offset=".60" stop-color="#c2c7c7"/><stop offset="1" stop-color="#72797a"/></linearGradient>
  <linearGradient id="pc-board" x2=".72" y2="1"><stop stop-color="#4b5150"/><stop offset=".45" stop-color="#373c3c"/><stop offset="1" stop-color="#272d2d"/></linearGradient>
  <linearGradient id="pc-dimm" x2=".84" y2=".35"><stop stop-color="#626967"/><stop offset=".14" stop-color="#333a3b"/><stop offset=".57" stop-color="#454b4b"/><stop offset="1" stop-color="#1e2426"/></linearGradient>
  <linearGradient id="pc-blade" x2=".78" y2=".88"><stop stop-color="#bac0bf"/><stop offset=".17" stop-color="#8e9596"/><stop offset=".64" stop-color="#4c5558"/><stop offset="1" stop-color="#383f42"/></linearGradient>
  <radialGradient id="pc-motor" cx=".35" cy=".26" r=".8"><stop stop-color="#899092"/><stop offset=".72" stop-color="#535a5c"/><stop offset="1" stop-color="#343a3c"/></radialGradient>
  <radialGradient id="pc-ground"><stop stop-color="#26292a" stop-opacity=".22"/><stop offset=".58" stop-color="#383b3d" stop-opacity=".12"/><stop offset="1" stop-color="#383b3d" stop-opacity="0"/></radialGradient>
  <pattern id="pc-perf" width="6" height="5.2" patternUnits="userSpaceOnUse"><path d="m1.6 .4 1.3 .75v1.5l-1.3 .75L.3 2.65v-1.5zm3 2.6 1.3 .75v1.5l-1.3 .75-1.3-.75v-1.5z" fill="#454b4c"/></pattern>
  <pattern id="pc-filter" width="4.6" height="4" patternUnits="userSpaceOnUse"><path d="m0 1 1.15-1 2.3 0L4.6 1v2l-1.15 1h-2.3L0 3Z" stroke="#979c9b" stroke-width=".6" fill="none"/></pattern>
  <pattern id="pc-slot-grill" width="7" height="5" patternUnits="userSpaceOnUse"><path d="M1 2h4" stroke="#464e4f" stroke-width="1.8"/></pattern>
  <pattern id="pc-knurl" width="2.5" height="2.5" patternUnits="userSpaceOnUse"><path d="M0 2.5 2.5 0" stroke="#bcc2bd" stroke-opacity=".45" stroke-width=".65"/></pattern>
  <filter id="pc-soft-contact" x="-.16" y="-.20" width="1.36" height="1.45"><feGaussianBlur stdDeviation="2.8"/></filter>
  <g id="pc-fastener"><circle r="2.6" fill="#505758"/><circle cy="-.3" r="2" fill="url(#pc-cast)"/><path d="m-1.1-1.1 2.2 2.2m0-2.2-2.2 2.2" stroke="#434b4d" stroke-width=".8"/></g>
  <g id="pc-capacitor"><path d="M-3.2 0v4c0 2 6.4 2 6.4 0V0Z" fill="#454c4c"/><ellipse rx="3.2" ry="2.1" fill="#c4c8c3"/><path d="M-1.6-.25h3.2m-1.5-.8v1.8" stroke="#8b918b" stroke-width=".55"/></g>
  <g id="pc-fan">
   <rect x="-50" y="-50" width="100" height="100" rx="5" fill="#333a3d" stroke="#686e6f" stroke-width="1.3"/>
   <path d="M-44-47h17l-8 8-10 3zm88 0-1 12-12-8zm0 94H27l8-9 9-2zm-88 0 1-12 12 9z" fill="#656d6f"/>
   <circle r="47.5" fill="#858b8b"/><circle cx=".6" cy=".9" r="46.5" fill="#191f21" stroke="#515a5c" stroke-width="1.8"/><circle r="43" fill="#252b2d" stroke="#11181a" stroke-width="2"/>
   <?php for ($i=0; $i<9; $i++): ?><g transform="rotate(<?= 40*$i ?>)"><path d="M-8-11C-15-19-18-30-11-39c7-4 19-5 28 0C9-36 1-24 4-13Z" fill="url(#pc-blade)" stroke="#30383b" stroke-width=".65"/><path d="M-10-38c5-2 12-3 18-2" fill="none" stroke="#c3c7c5" opacity=".55" stroke-width=".8"/></g><?php endfor; ?>
   <circle r="14" fill="#2d3436"/><circle r="12.5" fill="url(#pc-motor)" stroke="#969d9b" stroke-width=".7"/><circle r="8.4" fill="none" stroke="#686f70" stroke-width=".65"/>
   <?php foreach ([[-44,-44],[44,-44],[-44,44],[44,44]] as [$fx,$fy]): ?><use href="#pc-fastener" x="<?= $fx ?>" y="<?= $fy ?>"/><?php endforeach; ?>
  </g>
  <g id="pc-grommet"><rect width="18" height="49" rx="8" fill="#c1c6c5"/><rect x="1" y="1" width="16" height="46" rx="7" fill="#4f5658"/><rect x="4" y="3" width="10" height="41" rx="4.8" fill="#2e3537"/><path d="M4 11h10M4 20h10M4 29h10M4 38h10" stroke="#656b6c" stroke-width="1.3"/></g>
 </defs>

 <g aria-hidden="true" pointer-events="none">
  <ellipse cx="272" cy="372" rx="209" ry="34" transform="rotate(13 272 372)" fill="url(#pc-ground)"/>
  <path d="m72 332 101-45 280 92-98 39z" fill="#303536" opacity=".095" filter="url(#pc-soft-contact)"/>
 </g>

 <g id="chassis-frame">
  <?php foreach ([[13,10],[13,158],[374,10],[374,158]] as [$fx,$fz]) $block($fx,343,$fz,37,12,25,'graphite'); ?>
  <!-- Far tray, exhaust wall and floor meet at three separate folds. -->
  <g transform="<?= $plane('side',0,0,9) ?>">
   <path d="M0 0h421v343H0z" fill="url(#pc-tray)" stroke="#565c5d" stroke-width="1.2"/>
   <path d="M2 2h417v35H2z" fill="url(#pc-seam)"/>
   <path d="M8 17h246l13 12v211l-8 12H8z" fill="#9bA1a0" stroke="#767d7d" stroke-width="1.6"/>
   <path d="M11 20h240l13 11v208" stroke="#c3c7c5" fill="none" stroke-width="2"/>
   <path d="M275 17h39l8 9v215l-7 9h-41" fill="none" stroke="#767d7e" stroke-width="2.6"/>
   <use href="#pc-grommet" x="276" y="48"/><use href="#pc-grommet" x="276" y="118"/><use href="#pc-grommet" x="276" y="187"/>
   <path d="M331 20h64l6 7v203l-6 7h-64z" fill="#919899" stroke="#727a7b"/>
   <?php foreach ([40,120] as $y): ?><g transform="translate(341 <?= $y ?>)"><path d="m0 4 4-4h40l5 5v52l-5 6H4l-4-4z" stroke="#7c8383" fill="#9ba0a0"/><path d="M6 5h33l5 5v37" fill="none" stroke="#c0c5c4" stroke-width="1.4"/><use href="#pc-fastener" x="8" y="53"/></g><?php endforeach; ?>
   <path d="M13 263h234l12 12h117M14 269h229l12 12h122" fill="none" stroke="#787f80" stroke-width="1.5"/>
  </g>
  <g transform="<?= $plane('end',5,0,201) ?>">
   <path d="M0 2h195v340H0z" fill="url(#pc-rear)" stroke="#636a6a"/>
   <rect x="24" y="36" width="135" height="130" rx="9" fill="url(#pc-perf)"/>
   <g transform="translate(91 100) scale(1.16)"><use href="#pc-fan"/></g>
   <path d="M23 175h151v80H23z" fill="#697174" stroke="#aeb5b3" stroke-width="2"/>
   <?php for ($i=0; $i<6; $i++): ?><g transform="translate(28 <?= 179+$i*12 ?>)"><rect width="138" height="9" rx="2" fill="#909899"/><rect x="9" y="2" width="116" height="5" fill="url(#pc-slot-grill)"/><use href="#pc-fastener" x="132" y="4"/></g><?php endfor; ?>
   <path d="M157 37h26v114h-26z" fill="#626a6a" stroke="#b4b9b8" stroke-width="1.7"/>
   <path d="M4 8h5v321H4z" fill="#c1c6c5"/>
  </g>
  <g transform="<?= $plane('top',0,340,0) ?>">
   <path d="M0 0h421v202H0z" fill="url(#pc-floor)" stroke="#626867"/>
   <rect x="14" y="20" width="144" height="152" rx="8" fill="url(#pc-perf)" opacity=".8"/>
   <path d="M172 16h198l15 14v142H172l-6-9V29Z" fill="none" stroke="#798080" stroke-width="2"/>
   <path d="M176 18h191l13 12v129" stroke="#bbc1c0" stroke-width="2" fill="none"/>
   <?php foreach ([67,118] as $z): ?><path d="M218 <?= $z ?>h74" stroke="#646c6e" stroke-width="6"/><path d="M218 <?= $z+3 ?>h74" stroke="#c7cdca" stroke-width="1.2"/><?php endforeach; ?>
  </g>
  <?php $block(2,334,3,14,9,195,'steel'); $block(397,18,17,8,312,12,'graphite');
   foreach ([32,147] as $railZ) $block(12,337,$railZ,148,3,9,'graphite'); ?>
 </g>

 <!-- The tray is recessed behind the lip. Brass spacers carry the PCB above it. -->
 <g data-layer="board" data-anchor="<?= $anchor(239,214,24) ?>">
  <g class="contact" transform="<?= $plane('side',0,0,10) ?>"><path d="M18 34h243v209l-8 8H17z" fill="#162022" opacity=".65" filter="url(#pc-soft-contact)"/></g>
  <g class="detail">
   <?php foreach ([[23,37],[147,38],[247,37],[23,148],[247,150],[23,237],[147,237],[247,237]] as [$bx,$by]): ?>
    <path d="<?= 'M'.implode(' ', $project($bx,$by,9)).'L'.implode(' ', $project($bx,$by,22)) ?>" stroke="#7b7462" stroke-width="3.4"/>
   <?php endforeach; ?>
   <g transform="<?= $plane('side',0,0,20) ?>"><path d="M13 28h240l4 4v47l-3 3v33l4 3v122l-6 6H13z" fill="#1d2423" stroke="#72776b" stroke-width="2"/></g>
   <g transform="<?= $plane('side',0,0,24) ?>">
    <path d="M13 28h240l4 4v47l-3 3v33l4 3v122l-6 6H13z" fill="url(#pc-board)" stroke="#222927" stroke-width="1.5"/>
    <g stroke="#858c7e" stroke-width=".72" fill="none" opacity=".72">
    <?php for ($i=0; $i<11; $i++): ?><path d="M<?= 67+$i*3 ?> 134v<?= 9+$i ?>l12 10v13l14 11h<?= 23-$i ?>m<?= 49+$i*2 ?> 25 9-8v-13l14-12h<?= 7+$i ?>"/><?php endfor; ?>
    <?php for ($i=0; $i<8; $i++): ?><path d="M<?= 134+$i*3 ?> 45v<?= 7+$i ?>l8 7v13m<?= 64+$i ?> 47 8 7v26l-8 7"/><?php endfor; ?>
    </g>
    <?php foreach ([[23,37],[147,38],[247,37],[23,148],[247,150],[23,237],[147,237],[247,237]] as [$bx,$by]): ?><circle cx="<?= $bx ?>" cy="<?= $by ?>" r="4" fill="#a5a18b"/><use href="#pc-fastener" x="<?= $bx ?>" y="<?= $by ?>"/><?php endforeach; ?>
    <g fill="#262b29" stroke="#8a8f84" stroke-width=".55">
    <?php for ($i=0; $i<9; $i++): ?><rect x="<?= 46+$i*8 ?>" y="219" width="5" height="4"/><rect x="<?= 57+$i*7 ?>" y="59" width="4" height="7"/><?php endfor; ?>
    </g>
    <path d="M37 231h49m4 0h13m8 0h24M59 175h28m69 28h18m-67-60h14" fill="none" stroke="#c6cbc0" stroke-width=".9"/>
    <circle cx="59" cy="154" r="9" fill="#272f2e"/><circle cx="58" cy="153" r="7.6" fill="url(#pc-cast)" stroke="#bbc0b9"/><path d="M54 153h8m-4-3v6" stroke="#777e77"/>
    <?php foreach ([184,209] as $sy): ?><g transform="translate(36 <?= $sy ?>)"><rect width="128" height="7" y="2" rx="1.5" fill="#242a29"/><rect width="124" height="6" rx="1" fill="<?= $sy===184 ? '#a9afa9' : '#686e69' ?>"/><path d="M4 2.6h20m3 0h91" stroke="#333936" stroke-width="2.5"/><path d="m119 1 8-2 2 4-6 3" fill="#b5bab3"/></g><?php endforeach; ?>
    <path d="m189 194 9-9h27l13 11v21l-10 7h-37z" fill="url(#pc-cast)" stroke="#222929" stroke-width="2"/><path d="m194 209 22-18m-20 24 26-22m-18 24 21-18m-12 18 15-12" fill="none" stroke="#687074" stroke-width="2.2"/>
    <g fill="#222728" stroke="#767d76" stroke-width=".8"><rect x="42" y="231" width="30" height="6"/><rect x="164" y="231" width="27" height="7"/><rect x="198" y="230" width="21" height="8"/></g>
    <?php for ($i=0; $i<9; $i++): ?><circle cx="<?= 44+$i*3 ?>" cy="234" r=".8" fill="#c0b585"/><?php endfor; ?>
   </g>
   <?php $block(17,40,24,23,90,22,'steel'); $block(46,76,24,30,59,15,'graphite'); $block(73,41,24,75,21,14,'graphite'); ?>
   <g transform="<?= $plane('side',0,0,46) ?>">
    <path d="M17 39h22l14 14-3 50-10 11H17z" fill="url(#pc-cast)" stroke="#555d5d"/>
    <path d="m20 43 16 1 10 11-7 35-6 9H20z" fill="#7e8686"/><path d="m24 49 9 1 6 6-5 24m-13 12 16-4" fill="none" stroke="#c2c7c3" stroke-width="2"/>
   </g>
   <g transform="<?= $plane('side',0,0,39) ?>" stroke-width="2">
    <?php for ($i=0; $i<9; $i++): ?><path d="M49 <?= 80+5.8*$i ?>h24" stroke="#969e9d"/><path d="m<?= 77+7.7*$i ?> 45-3 13" stroke="#b0b6b5"/><?php endfor; ?>
   </g>
   <g transform="<?= $plane('side',0,0,29) ?>">
    <?php for ($i=0; $i<6; $i++): ?><use href="#pc-capacitor" x="83" y="<?= 86+8*$i ?>"/><use href="#pc-capacitor" x="<?= 89+10*$i ?>" y="70"/><?php endfor; ?>
    <rect x="93" y="83" width="54" height="54" rx="4" fill="#c1c5c1" stroke="#292e30"/><rect x="97" y="87" width="45" height="45" rx="2" fill="#464c48"/><path d="M148 87v45l-6 7h-35" fill="none" stroke="#999e98" stroke-width="2.8"/>
    <?php foreach ([167,180,193,206] as $sx): ?><g transform="translate(<?= $sx ?> 57)"><rect x="-2.7" y="0" width="6.4" height="119" fill="#242a29" stroke="#90958a"/><path d="M.5 3v47m0 4v61" stroke="#716d55" stroke-width="1.4"/><path d="m-3-4 6-1 1 7-6 2zm0 123 6-1 1 7-7 1z" fill="#b8bdb6" stroke="#434b46" stroke-width=".8"/></g><?php endforeach; ?>
   </g>
   <?php $block(235,77,24,13,61,12,'graphite'); ?>
   <g transform="<?= $plane('side',0,0,37) ?>" fill="#1c2222" stroke="#969c90" stroke-width=".55">
    <?php for ($i=0;$i<12;$i++): ?><path d="M237 <?= 79+4.8*$i ?>h3.7v3.2H237zm5.5 0h3.7v3.2h-3.7z"/><?php endfor; ?>
   </g>
  </g>
  <?php $outline(13,28,20,245,218,4); ?>
 </g>

 <g data-layer="cpu" data-anchor="<?= $anchor(120,111,36) ?>">
  <g class="detail">
   <?php $block(99,89,29,42,42,4,'pcb'); $block(103,93,33,34,34,3,'steel'); ?>
   <g transform="<?= $plane('side',0,0,36) ?>"><path d="m103 96 4-4h27l4 4v28l-4 4h-28l-3-3z" fill="url(#pc-cast)" stroke="#767c79"/><path d="M109 107h17m-17 4h21m-21 5h10" fill="none" stroke="#7d8580" stroke-width=".95"/><path d="m100 91 4 0-4 4z" fill="#beae77"/></g>
  </g>
  <?php $outline(99,89,29,42,42,7); ?>
 </g>

 <g data-layer="storage" data-drive="m2" data-anchor="<?= $anchor(150,156,33) ?>">
  <g class="contact" transform="<?= $plane('side',0,0,25) ?>"><path d="M104 150h90v20h-90z" fill="#151b1d" opacity=".55" filter="url(#pc-soft-contact)"/></g>
  <g class="detail">
   <?php $block(102,148,25,10,19,7,'graphite'); $block(109,146,30,84,20,2,'pcb'); ?>
   <g transform="<?= $plane('side',0,0,33) ?>"><path d="M111 147h78l4 4v11l-4 4h-78z" fill="#4e5551" stroke="#2c332f"/><path d="M119 149h16v14h-16zm19 0h19v14h-19z" fill="#252b2c"/><path d="M159 150h23v12h-23z" fill="#b7bbb1"/><path d="M162 153h16m-16 3h10" stroke="#5f6865" fill="none"/><use href="#pc-fastener" x="189" y="156"/></g>
  </g>
  <?php $outline(108,146,30,86,20,3); ?>
 </g>

 <g data-layer="ram" data-anchor="<?= $anchor(182,116,63) ?>">
  <?php
  // Keep physical back-to-front painter order. First pair occupies the alternate DIMM sockets.
  foreach ([167=>2, 180=>0, 193=>3, 206=>1] as $slotX=>$populationIndex): ?>
   <g data-stick="<?= $populationIndex ?>">
    <g class="contact" transform="<?= $plane('side',0,0,26) ?>"><path d="m<?= $slotX+2 ?> 60 10 4v116l-10-4z" fill="#151c1c" opacity=".72" filter="url(#pc-soft-contact)"/></g>
    <g class="detail">
     <?php $block($slotX-1.5,58,29,3.8,114,36,'pcb'); ?>
     <g transform="<?= $plane('end',$slotX+2.5,58,67) ?>">
      <path d="M3 0h25l4 4v9l-2 3v80l3 4v10l-5 5H3l-2-3v-13l2-4V17l-3-4V4z" fill="url(#pc-dimm)" stroke="#252b2c" stroke-width="1.1"/>
      <path d="m4 3 19 1 6 7-1 11-7-8H6z" fill="#727976"/>
      <path d="m4 24 8-6 12 12v43l-7 9-11-9z" fill="#414847"/><path d="m6 25 6-5 10 10v35" fill="none" stroke="#9da39b" stroke-width="1.1"/>
      <?php foreach ([34,45,56,67] as $ry): ?><path d="m7 <?= $ry ?> 15 9v4l-15-9z" fill="#2b3231"/><path d="m7 <?= $ry ?> 15 9" stroke="#7a837c" stroke-width=".85"/><?php endforeach; ?>
      <path d="m5 99 18-12 5 5-19 15H5z" fill="#797f7a"/><path d="M32 21v71" stroke="#a89d6e" stroke-width="2"/><path d="m4 6 18 1 4 4m-20 99 17-3" fill="none" stroke="#b4bab3" stroke-width="1.15"/>
     </g>
     <g transform="<?= $plane('side',0,0,67) ?>"><path d="M<?= $slotX-1.6 ?> 61h4.3v108h-4.3z" fill="url(#pc-cast)"/><path class="memory-stripe" d="M<?= $slotX+.65 ?> 68v93" stroke="#777e78" stroke-width="1.5"/></g>
    </g>
    <?php $outline($slotX-1.6,58,29,4.2,114,38); ?>
   </g>
  <?php endforeach; ?>
 </g>

 <g data-layer="cooler" data-anchor="<?= $anchor(149,113,103) ?>">
  <g class="contact" transform="<?= $plane('side',0,0,25) ?>"><path d="M94 78h70l18 20v60h-78z" fill="#252b2a" opacity=".55" filter="url(#pc-soft-contact)"/></g>
  <g class="detail">
   <?php $block(100,93,37,40,36,9,'steel'); ?>
   <g transform="<?= $plane('top',0,104,0) ?>" fill="none" stroke-width="4.8">
    <?php foreach ([100,111,124,136] as $pipe): ?><path d="M<?= $pipe ?> 40q-11 7-9 29v31" stroke="#8d8880"/><path d="M<?= $pipe-1 ?> 43q-8 6-7 26v28" stroke="#d0c9b8" stroke-width="1.5"/><?php endforeach; ?>
   </g>
   <?php $block(87,72,55,62,76,73,'steel'); ?>
   <g transform="<?= $plane('top',0,72,0) ?>">
    <path d="M87 55h62v73H87z" fill="url(#pc-cast)"/>
    <?php for ($fin=56;$fin<128;$fin+=3.4): ?><path d="M88 <?= $fin ?>h58" stroke="#656e71" stroke-width="1.1"/><path d="M88 <?= $fin+1 ?>h58" stroke="#e1e3df" stroke-width=".85"/><?php endfor; ?>
   </g>
   <g transform="<?= $plane('side',0,0,128) ?>">
    <path pointer-events="visiblePainted" d="m87 78 5-6h50l7 7v62l-6 7H94l-7-6z" fill="url(#pc-cast)" stroke="#737a7b"/>
    <path d="m94 82 8-5h32l8 7v50l-8 8h-32l-8-8z" fill="#969c9c"/><path d="m99 132 30-48m-20 48 26-41" stroke="#cbd0cb" stroke-width="2"/>
    <?php foreach ([[95,82],[108,79],[133,80],[140,137],[125,141],[99,140]] as [$tx,$ty]): ?><circle cx="<?= $tx ?>" cy="<?= $ty ?>" r="2.6" fill="#686f70"/><circle cx="<?= $tx-.55 ?>" cy="<?= $ty-.7 ?>" r="1.6" fill="#c3c7c2"/><?php endforeach; ?>
   </g>
   <?php $block(149,73,52,11,78,77,'graphite'); ?>
   <g transform="<?= $plane('end',160,73,129) ?>"><g transform="translate(38.5 39) scale(.76)"><use href="#pc-fan"/></g></g>
  </g>
  <?php $outline(87,72,53,73,79,76); ?>
 </g>

 <g data-layer="psu" data-anchor="<?= $anchor(97,291,169) ?>">
  <g class="contact" transform="<?= $plane('top',0,339,0) ?>"><path d="M8 15h155v163H8z" fill="#171c1d" opacity=".68" filter="url(#pc-soft-contact)"/></g>
  <g class="detail">
   <?php $block(9,254,20,150,83,150,'graphite'); ?>
   <g transform="<?= $plane('top',9,254,20) ?>">
    <path d="m2 4 3-3h140l4 4v141l-4 3H3L1 146Z" fill="url(#pc-screen)" stroke="#767c7b" stroke-width="1.2"/>
    <g transform="translate(76 74) scale(1.22)"><use href="#pc-fan"/></g>
    <g fill="none" stroke="#bec3c0" stroke-width="1.7"><?php foreach ([24,33,42,51,60] as $radius): ?><circle cx="76" cy="74" r="<?= $radius ?>"/><?php endforeach; ?><path d="m32 30 86 88m-85 0 86-88"/></g>
   </g>
   <g transform="<?= $plane('side',9,254,170) ?>">
    <path d="M3 4h145v74H3z" fill="url(#pc-carbon)" stroke="#61696a"/>
    <path d="M16 16h70l7 7v43H16Z" fill="#505759"/><path d="M22 23h36m-36 7h56m-56 6h40" stroke="#a7aeaa" stroke-width="1.3"/>
    <rect x="23" y="48" width="48" height="10" fill="url(#pc-filter)"/>
    <path d="m106 18 24 0-16 45H92zm26 0h5l-15 45h-5z" fill="#5c6464"/>
    <?php foreach ([[6,7],[142,7],[6,74],[142,74]] as [$px,$py]): ?><use href="#pc-fastener" x="<?= $px ?>" y="<?= $py ?>"/><?php endforeach; ?>
   </g>
   <g transform="<?= $plane('end',159,254,170) ?>">
    <path d="M8 8h132v67H8z" fill="url(#pc-perf)"/>
    <?php foreach ([[16,16,46],[72,16,42],[16,44,26],[53,44,26],[88,44,26]] as [$sx,$sy,$sw]): ?><g transform="translate(<?= $sx ?> <?= $sy ?>)"><rect width="<?= $sw ?>" height="15" rx="2" fill="#1c2224" stroke="#747b79"/><path d="M4 4h<?= $sw-8 ?>m-<?= $sw-8 ?> 6h<?= $sw-8 ?>" fill="none" stroke="#5e6665" stroke-width="2" stroke-dasharray="3 3"/></g><?php endforeach; ?>
   </g>
  </g>
  <?php $outline(9,254,20,150,83,150); ?>
 </g>

 <g data-layer="gpu" data-anchor="<?= $anchor(196,204,145) ?>">
  <g class="contact" transform="<?= $plane('side',0,0,24) ?>"><path d="M15 187h253l12 15-8 26H16z" fill="#151b1b" opacity=".64" filter="url(#pc-soft-contact)"/></g>
  <g class="detail">
   <!-- The edge connector is in the PCIe slot. The backplate faces up and the fin bank faces the open side. -->
   <?php $block(15,185,28,258,4,121,'pcb'); $block(17,191,36,249,26,107,'graphite'); ?>
   <g transform="<?= $plane('side',0,0,145) ?>">
    <path d="M17 190h239l15 6v16l-9 8H24l-7-6z" fill="#4f5758" stroke="#282f31"/>
    <path d="M31 195h92l9 6-6 12H32zm120 0h99l9 8-8 9H148z" fill="#242c2e"/>
    <?php for ($i=35;$i<250;$i+=4.3): ?><path d="m<?= $i ?> 196-3 15" stroke="#a9afad" stroke-width="1.4"/><?php endfor; ?>
    <path d="m19 188 52 1-9 7H33l-8 8-8-2zm107 0h28l-12 29h-22l9-15zm109 29 15-21h15l-10 17-7 4z" fill="url(#pc-cast)" stroke="#687071" stroke-width=".8"/>
    <path d="M29 218h90m33 0h77" stroke="#90999a" stroke-width="1.3"/>
   </g>
   <g transform="<?= $plane('end',273,185,149) ?>"><path d="M0 7 7 0h106l8 6v22l-8 4H9l-9-7z" fill="url(#pc-carbon)" stroke="#30383b"/><path d="M14 10h91m-91 5h91m-91 5h91" stroke="#969e9e" stroke-width="1.6"/></g>
   <g transform="<?= $plane('top',0,185,0) ?>">
    <path d="M15 29h246l14 12v95l-15 14H26l-11-9z" fill="url(#pc-cast)" stroke="#41494a" stroke-width="2"/>
    <path d="M22 34h198l-34 45-6 53-8 11H30l-8-8z" fill="#767e7f"/>
    <path d="M29 40h144l-18 24H74l-18 19H29Z" fill="#899192"/><path d="M35 134h131l6-52 41-45" fill="none" stroke="#bcc2c0" stroke-width="2"/>
    <path d="m210 57 19-17h24l13 9v71l-15 14h-46l-8-11z" fill="#3b4345" stroke="#d5d8d3" stroke-width="1.4"/>
    <?php for ($i=0;$i<9;$i++): ?><path d="m<?= 207+$i*5.2 ?> <?= 65-$i*2 ?>-4 55" stroke="#91999a" stroke-width="2.4"/><?php endfor; ?>
    <?php foreach ([[28,40],[29,135],[120,52],[126,119],[184,82],[254,45],[256,131]] as [$gx,$gz]): ?><use href="#pc-fastener" x="<?= $gx ?>" y="<?= $gz ?>"/><?php endforeach; ?>
    <path d="m65 93 24-25m-13 29 26-28m-13 30 29-31" stroke="#646e6f" stroke-width="3"/>
   </g>
   <?php $block(13,181,31,4,41,116,'steel'); $block(185,181,116,26,7,15,'graphite'); ?>
   <g transform="<?= $plane('top',185,181,116) ?>" stroke="#657071" stroke-width="2"><?php foreach ([4,10,16,22] as $cx): ?><path d="M<?= $cx ?> 3v3m0 3v3"/><?php endforeach; ?></g>
  </g>
  <?php $outline(14,185,29,259,35,121); ?>
 </g>

 <?php // SATA drives occupy floor mounts only when present in the configuration.
 foreach (['sata35'=>[248,308,57,120,21,98], 'sata25'=>[257,283,64,100,8,70]] as $mount=>[$x,$y,$z,$w,$h,$d]): ?>
 <g data-layer="storage" data-drive="<?= $mount ?>" style="display:none" data-anchor="<?= $anchor($x+$w/2,$y,$z+$d/2) ?>">
  <g class="detail">
   <?php $block($x-3,$y+$h,$z,$w+6,4,$d,'rail'); $block($x,$y,$z,$w,$h,$d,'graphite'); ?>
   <g transform="<?= $plane('top',$x,$y,$z) ?>">
    <rect x="3" y="3" width="<?= $w-6 ?>" height="<?= $d-6 ?>" rx="5" fill="<?= $mount==='sata35'?'url(#pc-cast)':'url(#pc-carbon)' ?>" stroke="#585e60"/>
    <?php if ($mount==='sata35'): ?><circle cx="65" cy="47" r="32" fill="none" stroke="#929898" stroke-width="2"/><?php endif; ?>
    <rect x="14" y="14" width="46" height="30" rx="1" fill="#e1e4db"/><path d="M19 21h33m-33 5h24m-24 5h31" stroke="#636967" stroke-width="2"/>
    <?php foreach ([[7,7],[$w-7,7],[7,$d-7],[$w-7,$d-7]] as [$sx,$sy]): ?><use href="#pc-fastener" x="<?= $sx ?>" y="<?= $sy ?>"/><?php endforeach; ?>
   </g>
  </g>
  <?php $outline($x,$y,$z,$w,$h,$d); ?>
 </g>
 <?php endforeach; ?>

 <g data-layer="case" data-anchor="<?= $anchor(423,101,58) ?>">
  <!-- The front cassette, upper stamping and open-side sill occlude the hardware behind them. -->
  <g class="case-shell">
   <?php $block(398,15,179,15,312,13,'graphite'); ?>
   <g transform="<?= $plane('side',0,0,194) ?>">
    <path d="M391 23h15v301h-15l-5-6V29z" fill="#484e50"/>
    <?php foreach ([34,177] as $fy): ?><path d="M389 <?= $fy ?>h13v125h-13z" fill="#5c6365"/><path d="M390 <?= $fy+7 ?>h4v111h-4z" fill="#303739"/><?php endforeach; ?>
   </g>

   <?php $block(408,3,2,13,338,199,'graphite'); ?>
   <defs>
    <clipPath id="pc-intake-aperture"><polygon points="<?= $polygon([[423,14,183],[423,14,29],[423,22,19],[423,315,19],[423,325,29],[423,325,181],[423,317,186],[423,20,186]]) ?>"/></clipPath>
   </defs>
   <g clip-path="url(#pc-intake-aperture)">
    <g transform="<?= $plane('end',408,0,204) ?>">
     <path d="M0 0h204v345H0z" fill="#242b2e"/>
     <?php foreach ([96,239] as $fy): ?><g transform="translate(99 <?= $fy ?>) scale(1.41)"><use href="#pc-fan"/></g><?php endforeach; ?>
    </g>
    <g transform="<?= $plane('end',423,0,204) ?>">
     <path d="M14 9h177v34H14z" fill="url(#pc-seam)"/>
     <path d="M16 12h170v313H16z" fill="url(#pc-filter)" opacity=".30"/>
     <?php for ($rib=24; $rib<=181; $rib+=10.5): ?>
      <path d="M<?= $rib+2.7 ?> 12v309" stroke="#141a1d" stroke-width="2.8" opacity=".64"/>
      <path d="M<?= $rib ?> 12v309" stroke="#525a5d" stroke-width="2.5"/>
      <path d="M<?= $rib-.85 ?> 12v309" stroke="#9da3a3" stroke-width=".7"/>
     <?php endfor; ?>
    </g>
   </g>
   <g transform="<?= $plane('end',423,0,204) ?>">
    <path d="m0 7 5-7h194l5 5v333l-5 7H5l-5-6z M18 20v297l5 8h152l10-10V22l-10-8H21z" fill="url(#pc-bezel)" fill-rule="evenodd" stroke="#454c4e" stroke-width="1.5"/>
    <path d="M4 8 9 3h185l5 5v326l-5 5H8l-4-5z M12 16v305l7 11h160l13-14V19l-11-12H19z" fill="url(#pc-rail-side)" fill-rule="evenodd"/>
    <path d="M18 318V20l4-6h153l10 8" fill="none" stroke="#161d20" stroke-width="2.6"/>
    <path d="M185 23v291l-10 11H25" fill="none" stroke="#71797b" stroke-width="1.6"/>
    <path d="M5 9v324m191-321v318" fill="none" stroke="#eceee9" stroke-width="1.25"/>
    <path d="M6 337h187" stroke="#6c7474" stroke-width="2"/>
   </g>

   <g transform="<?= $plane('top',0,5,0) ?>">
    <path d="M0 0h419v203h-66l-12-12V61l-6-5H25l-7 6v118l6 6h119l13 12v5H0z" fill="#50585a" fill-rule="evenodd" stroke="#4d5456"/>
   </g>
   <g transform="<?= $plane('top',0,0,0) ?>">
    <path d="M0 2 4 0h413l5 5v194l-5 5h-64l-12-12V61l-6-5H25l-7 6v118l6 6h119l13 12v6H3l-3-4z" fill="url(#pc-rail-top)" fill-rule="evenodd" stroke="#747b7c" stroke-width="1.2"/>
    <path d="M156 198l-13-12H24l-6-6V62l7-6h310l6 5v131l12 12" fill="none" stroke="#f4f5ef" stroke-width="1.5"/>
    <path d="m18 11 4-4h309l4 5v30l-5 5H21l-3-4z" fill="#a5abac" stroke="#8c9394"/>
    <path d="m23 14 3-3h300l4 3v24l-4 4H25l-2-3z" fill="url(#pc-perf)"/>
    <path d="M352 10h2v183h-2z" fill="#aab0ae"/>
    <g transform="translate(27 192)"><path d="M0 1h24m67 0h24" stroke="#737b7b" stroke-width="4.2"/><path d="M0 3h24m67 0h24" stroke="#f3f4ee" stroke-width="1"/></g>
    <g transform="translate(369 18)">
     <path d="M2 2h33v154H2z" fill="#b2b8b7" stroke="#cfd3d0"/>
     <circle cx="18" cy="19" r="10" fill="#747c7d"/><circle cx="18" cy="18" r="8.4" fill="url(#pc-cast)" stroke="#d5d9d4"/>
     <path d="M18 13v4m-3-1.5a4.2 4.2 0 1 0 6 0" fill="none" stroke="#596164" stroke-width="1.1"/>
     <?php foreach ([48,72] as $usb): ?><rect x="9" y="<?= $usb ?>" width="18" height="8" rx="1" fill="#444d50" stroke="#e0e3dd"/><path d="M12 <?= $usb+5 ?>h12" stroke="#989fa0" stroke-width="1.8"/><?php endforeach; ?>
     <rect x="12" y="100" width="12" height="4.6" rx="2.3" fill="#52595b" stroke="#d8dcda"/>
     <circle cx="18" cy="126" r="4.5" fill="#40484a" stroke="#e3e5e0"/><circle cx="18.4" cy="126.4" r="2.1" fill="#292f30"/>
    </g>
    <?php foreach ([[8,9],[9,193],[409,14],[410,192]] as [$tx,$tz]): ?><use href="#pc-fastener" x="<?= $tx ?>" y="<?= $tz ?>"/><?php endforeach; ?>
   </g>

   <g transform="<?= $plane('side',0,0,204) ?>">
    <path d="M0 3 4 0h152v4l-9 8H0z M354 0h63l5 4v8h-59l-9-8z" fill="url(#pc-rail-side)" stroke="#686f70" stroke-width="1"/>
    <path d="M3 1h150m204 0h59" stroke="#f5f6f0" stroke-width="1.6"/>
    <path d="M0 12h8v316l-8 8z" fill="#b7bdbc" stroke="#777e7e"/>
    <path d="M412 12h10v321l-10 4z" fill="url(#pc-rail-side)" stroke="#757c7b"/>
    <path d="m0 331 54-2 12-6h291l12 5h53v13l-5 5H4l-4-5z" fill="url(#pc-rail-side)" stroke="#6d7576" stroke-width="1.1"/>
    <path d="m6 332 47-1 13-6h290l14 5h45" fill="none" stroke="#eceeeb" stroke-width="1.4"/>
    <path d="M5 343h410" fill="none" stroke="#737a7b" stroke-width="1.7"/>
    <?php foreach ([[5,7],[416,7],[5,337],[416,337],[45,336],[377,336]] as [$rx,$ry]): ?><use href="#pc-fastener" x="<?= $rx ?>" y="<?= $ry ?>"/><?php endforeach; ?>
   </g>
  </g>
  <?php $outline(0,0,0,422,346,204); ?>
 </g>

 <g id="pc-callout" aria-hidden="true" pointer-events="none">
  <path id="leader" fill="none" stroke="#786725" stroke-width="1.15"/>
  <circle id="leader-dot" r="3.5" fill="#facc15" stroke="#4b452f" stroke-width="1"/>
  <g transform="translate(400 26)"><rect width="114" height="26" rx="2" fill="#facc15"/><text id="leader-label" x="57" y="17" text-anchor="middle" fill="#373737" font-size="11" font-weight="800">RAM</text></g>
 </g>
</svg>
