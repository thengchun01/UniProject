/* Tasto: presentation-only pagination for explicitly registered collections.
 * Filtering and sorting remain owned by the original page. No rows are cloned,
 * removed, disabled or submitted differently. Existing server pagers are separate.
 */
(function(){
    "use strict";
    const rules=[
        [".directory-table > tbody","tr[data-directory-row]","Accounts",10],
        [".sched-class-table > tbody","tr[data-class-group]","Classes",5],
        [".txn-ledger > tbody","tr","Transactions",10],
        ["#courseCards",".course-card","Courses",9],
        [".course-request-admin-list",".course-request-admin-card","Requests",5],
        [".availability-roster",".availability-row","Teachers",5],
        [".teacher-permission-list",".teacher-permission-row","Teaching courses",5],
        [".teacher-match-table tbody","tr","Matching teachers",5],
        ["#seriesTeacherRows,#createTeacherRows","tr","Teachers",5],
        ["#seriesStudentRows,#createStudentRows,#schedEditStudentRows","tr","Students",5],
        [".workspace-list",".workspace-list-item","Overview records",5],
        [".profile-class-list",".profile-class-row","Registered classes",5],
        [".achievement-rank > ul","li","Songs",5],
        ["#songs-list-body,#personal-list",".songs-row","Songs",10],
        ["#songs-piece-cards",":not(template)","Song versions",5],
        [".shop-tracks",".shop-track","Shop songs",5],
        [".ranking-song-list",".ranking-song-option","Song versions",5],
        [".tutorial-list",".tutorial-card","Lessons",9]
    ];
    const states=new WeakMap(),registered=new Set();
    const hidden="data-psm-page-hidden";
    let serial=0;
    function windowFor(total,requested,size){
        const effectiveSize=size===Infinity?Math.max(1,total):size;
        const pages=Math.max(1,Math.ceil(total/effectiveSize));
        const page=Math.max(1,Math.min(pages,Number.isInteger(requested)?requested:1));
        const start=(page-1)*effectiveSize;
        return {page,pages,start,end:Math.min(page*effectiveSize,total)};
    }
    function pageNumbers(page,pages){
        if(pages<=7)return Array.from({length:pages},(_,i)=>i+1);
        const result=[...new Set([1,pages,...(page<=3?[2,3,4,5]:page>=pages-2?[pages-4,pages-3,pages-2,pages-1]:[page-1,page,page+1])])].sort((a,b)=>a-b);
        return result.flatMap((n,i)=>i&&n-result[i-1]>1?[null,n]:[n]);
    }
    function el(tag,cls,text){
        const node=document.createElement(tag);if(cls)node.className=cls;if(text!==undefined)node.textContent=text;return node;
    }
    function icon(name){
        const ns="http://www.w3.org/2000/svg",svg=document.createElementNS(ns,"svg"),use=document.createElementNS(ns,"use");
        svg.setAttribute("class","psm-icon");svg.setAttribute("viewBox","0 0 24 24");svg.setAttribute("aria-hidden","true");svg.setAttribute("focusable","false");
        use.setAttribute("href","#psm-icon-"+name);svg.append(use);return svg;
    }
    function button(label,fn,name){
        const b=el("button","psm-page-btn");b.type="button";b.setAttribute("aria-label",label);
        if(name)b.append(icon(name));else b.textContent=label;
        b.addEventListener("click",fn);return b;
    }
    function candidates(state){
        return [...state.list.children].filter(row=>row.matches(state.selector)&&
            // Keep empty-state/summary rows and spanning table labels outside pagination.
            !(row.tagName==="TR"&&(row.cells.length<2||[...row.cells].some(c=>c.rowSpan>1))));
    }
    function render(state,requested,resetOnChange=false){
        const rows=candidates(state);
        // Read page-owned visibility without our own display:none attribute.
        rows.forEach(row=>row.removeAttribute(hidden));
        const visible=rows.filter(row=>!row.hidden&&getComputedStyle(row).display!=="none");
        const changed=visible.length!==state.visible.length||visible.some((row,i)=>row!==state.visible[i]);
        const selected=resetOnChange&&changed?1:requested;
        const {page,pages,start,end}=windowFor(visible.length,selected,state.size);
        state.visible=visible;state.page=page;state.pages=pages;
        visible.forEach((row,i)=>row.toggleAttribute(hidden,i<start||i>=end));
        // Keep the size selector available whenever choosing 5 could split the
        // collection, even if the current 10/All selection fits on one page.
        for(const bar of state.bars){
            bar.nav.hidden=visible.length<=5;
            bar.controls.hidden=pages<=1;
            bar.sizeSelect.value=state.sizeValue;
            bar.count.textContent=visible.length?"Showing "+(start+1)+"–"+end+" of "+visible.length:"0 items";
            bar.prev.disabled=page===1;bar.next.disabled=page===pages;
            const key=page+":"+pages;
            if(bar.pageKey!==key){
                bar.pageKey=key;bar.numbers.replaceChildren();
                for(const number of pageNumbers(page,pages)){
                    if(number===null){const gap=el("span","psm-page-gap","…");gap.setAttribute("aria-hidden","true");bar.numbers.append(gap);continue;}
                    const b=button(String(number),()=>{
                        render(state,number);
                        bar.numbers.querySelector('[aria-current="page"]')?.focus({preventScroll:true});
                    });
                    b.setAttribute("aria-label","Page "+number+(number===pages?", last page":""));
                    if(number===page)b.setAttribute("aria-current","page");
                    bar.numbers.append(b);
                }
            }
            bar.position.textContent="Page "+page+" of "+pages;
        }
    }
    function attach(list,selector,label,size){
        if(states.has(list))return states.get(list);
        const state={list,selector,defaultSize:size,size,sizeValue:String(size),page:1,pages:1,visible:[],bars:[],queued:false};
        states.set(list,state);registered.add(state);
        if(!list.id)list.id="psm-paged-list-"+(++serial);
        function makeBar(placement){
            const nav=el("nav","psm-list-pagination");nav.hidden=true;nav.setAttribute("aria-label",label+" pages, "+placement);nav.classList.add("psm-pagination-"+placement);
            const count=el("span","psm-page-count");if(placement==="top"){count.setAttribute("role","status");count.setAttribute("aria-live","polite");}
            const sizeLabel=el("label","psm-page-size-label");
            sizeLabel.append(document.createTextNode("Show "));
            const sizeSelect=el("select","psm-page-size-select");sizeSelect.setAttribute("aria-label",label+" items per page");
            const sizeOptions=[5,10];
            if(!sizeOptions.includes(size))sizeOptions.splice(1,0,size);
            sizeOptions.forEach(value=>{
                const option=el("option","",String(value)+(value===size&&!([5,10].includes(size))?" (default)":""));
                option.value=String(value);sizeSelect.append(option);
            });
            const allOption=el("option","","All");allOption.value="all";sizeSelect.append(allOption);
            sizeSelect.value=String(size);
            sizeSelect.addEventListener("change",()=>{
                state.sizeValue=sizeSelect.value;
                state.size=state.sizeValue==="all"?Infinity:Number(state.sizeValue);
                render(state,1);
            });
            sizeLabel.append(sizeSelect,document.createTextNode(" items"));
            const controls=el("div","psm-page-controls");
            const prev=button("Previous page",()=>render(state,state.page-1),"chevron-left");
            const next=button("Next page",()=>render(state,state.page+1),"chevron-right");
            const numbers=el("div","psm-page-numbers"),position=el("span","psm-page-position");
            for(const b of [prev,next])b.setAttribute("aria-controls",list.id);
            controls.append(prev,numbers,position,next);nav.append(count,sizeLabel,controls);
            return {nav,count,sizeLabel,sizeSelect,controls,prev,next,numbers,position,pageKey:""};
        }
        const top=makeBar("top"),bottom=makeBar("bottom");
        state.bars=[top,bottom];
        // Put the pager outside the table / horizontal scrolling wrapper.
        let anchor=list.tagName==="TBODY"?list.closest("table"):list;
        while(anchor?.parentElement?.matches(".directory-table-scroll,.sched-table-scroll,.table-wrapper,.teacher-match-table,.ranking-table-wrap,.responsive-table-scroll"))anchor=anchor.parentElement;
        anchor.before(top.nav);
        anchor.after(bottom.nav);
        list.setAttribute("data-psm-paged","");
        render(state,1);
        // Watch only changes to direct children or direct-child filters.
        // Do not react to our own page attribute or changes inside each record.
        state.observer=new MutationObserver(records=>{
            if(!records.some(r=>r.type==="childList"?r.target===list:r.target.parentElement===list))return;
            if(state.queued)return;state.queued=true;
            requestAnimationFrame(()=>{
                state.queued=false;if(list.isConnected)render(state,state.page,true);
            });
        });
        state.observer.observe(list,{childList:true,subtree:true,attributes:true,attributeFilter:["hidden","style","class"]});
        return state;
    }
    function scan(){
        for(const [selector,item,label,size] of rules)document.querySelectorAll(selector).forEach(list=>attach(list,item,label,size));
        // Explicit opt-in for additional independent collections.
        document.querySelectorAll("[data-psm-paginate]").forEach(list=>attach(list,list.dataset.psmItem||"*",list.dataset.psmLabel||"Items",Math.max(1,Number(list.dataset.psmPaginate)||10)));
    }
    function reveal(target){
        if(typeof target==="string")target=document.getElementById(target);
        if(!target)return false;
        for(const state of registered){
            if(!state.list.contains(target))continue;
            const row=candidates(state).find(row=>row===target||row.contains(target));
            if(!row)continue;
            render(state,state.page);
            const index=state.visible.indexOf(row);
            if(index<0)return false;
            render(state,state.size===Infinity?1:Math.floor(index/state.size)+1);
            return true;
        }
        return false;
    }
    function revealHash(){
        let id;try{id=decodeURIComponent(location.hash.slice(1));}catch{return;}
        const target=id&&document.getElementById(id);
        if(target&&reveal(target))requestAnimationFrame(()=>target.scrollIntoView({block:"center"}));
    }
    function init(){
        scan();
        document.querySelectorAll(".availability-row.is-selected,.ranking-song-option.active").forEach(reveal);
        revealHash();
    }
    window.PSMPagination={scan,reveal};
    window.addEventListener("hashchange",revealHash);
    document.addEventListener("click",event=>{
        const link=event.target.closest?.("a.txn-commission-jump");
        if(!link||event.ctrlKey||event.metaKey||event.altKey||event.shiftKey)return;
        const target=document.getElementById(link.hash.slice(1));
        if(target&&reveal(target)){
            event.preventDefault();
            history.replaceState(null,"",link.hash);
            target.scrollIntoView({block:"center"});
            target.setAttribute("tabindex","-1");target.focus({preventScroll:true});
        }
    });
    if(document.readyState==="loading")document.addEventListener("DOMContentLoaded",init,{once:true});else init();
})();
