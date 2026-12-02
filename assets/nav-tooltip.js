(() => {
    const nav = document.getElementById('loote-floating-nav');
    const tip = document.getElementById('loote-nav-tip');
    if (!nav || !tip) return;
    let target, timer;
    function hide() {
        clearTimeout(timer);
        target?.removeAttribute('aria-describedby');
        target = null;
        tip.setAttribute('aria-hidden','true');
        nav.classList.remove('tip-open');
    }
    function position() {
        if (!target) return;
        const rect = target.getBoundingClientRect();
        const half = tip.offsetWidth / 2 + 5;
        tip.style.left = Math.max(half,Math.min(innerWidth-half,rect.left+rect.width/2))+'px';
        tip.style.top = rect.bottom+7+'px';
    }
    function show(control) {
        clearTimeout(timer);
        if (control===target && tip.getAttribute('aria-hidden')==='false') return;
        hide();
        target=control;
        timer=setTimeout(()=>{
            tip.textContent=control.dataset.navTip;
            control.setAttribute('aria-describedby',tip.id);
            nav.classList.add('tip-open');
            position();
            tip.setAttribute('aria-hidden','false');
        },250);
    }
    function leave() {clearTimeout(timer);timer=setTimeout(hide,120);}
    nav.querySelectorAll('[data-nav-tip]').forEach(control=>{
        control.addEventListener('pointerenter',e=>{if(e.pointerType==='mouse')show(control);});
        control.addEventListener('pointerleave',leave);
        control.addEventListener('focus',()=>{if(control.matches(':focus-visible'))show(control);});
        control.addEventListener('blur',hide);
        control.addEventListener('click',hide);
    });
    tip.addEventListener('pointerenter',()=>clearTimeout(timer));
    tip.addEventListener('pointerleave',leave);
    document.addEventListener('keydown',e=>{if(e.key==='Escape')hide();});
    window.addEventListener('resize',position);
    window.addEventListener('scroll',position,{passive:true});
})();
