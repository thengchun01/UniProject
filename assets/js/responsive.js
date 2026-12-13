(() => {
    // Preserve semantic tables and their existing pagination. Only wrap
    // ordinary tables lacking a dedicated scroll container, not timetables,
    // ledger cards, piano-roll grids or controls inside dialogs.
    function init() {
        const selector='.account-page-content table.data-table, .workspace-page table.data-table, .studio-rankings-page table.data-table, .courses-page table.data-table';
        document.querySelectorAll(selector).forEach(table=>{
            if(table.closest('.responsive-table-scroll,.table-wrapper,.sched-table-scroll,.directory-table-wrap,.teacher-match-table,.ranking-table-wrap,.txn-wrap,dialog,.modal-overlay'))return;
            const wrap=document.createElement('div');
            wrap.className='responsive-table-scroll';
            const heading=table.closest('section')?.querySelector('h2,h3');
            wrap.setAttribute('role','region');
            wrap.setAttribute('aria-label',heading?.textContent.trim()||'Scrollable data table');
            table.before(wrap);wrap.append(table);
            const update=()=>{
                if(window.matchMedia('(max-width:900px)').matches&&wrap.scrollWidth>wrap.clientWidth+1)wrap.tabIndex=0;
                else wrap.removeAttribute('tabindex');
            };
            if(window.ResizeObserver)new ResizeObserver(update).observe(wrap);
            window.addEventListener('resize',update,{passive:true});update();
        });
    }
    if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',init);
    else init();
})();
