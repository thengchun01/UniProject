/* Shared progression-lock explanation. A locked item is an explanatory action,
   not an inaccessible disabled control. Backend authorization is unchanged. */
(function(){
 let showing=false;
 async function explain(el){
   if(showing)return;
   showing=true;
   try{
     const title=el.dataset.lockTitle||'Content locked';
     const message=el.dataset.lockMessage||'Complete the previous tutorial first.';
     if(el.dataset.lockUrl){
       const yes=await PSMModal.confirm({title,message,confirmText:el.dataset.lockAction||'Continue tutorials',cancelText:'Close'});
       if(yes)window.location.href=el.dataset.lockUrl;
     }else await PSMModal.alert({title,message});
   }finally{showing=false;if(document.contains(el))el.focus?.({preventScroll:true});}
 }
 document.addEventListener('click',e=>{
   const el=e.target.closest('[data-studio-lock]');
   if(!el)return;
   e.preventDefault();e.stopPropagation();explain(el);
 },true);
})();
