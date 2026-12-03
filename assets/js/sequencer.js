/* Tasto piano-roll editor. All project data stays on this browser until exported. */
(function(){
"use strict";
const panel=document.getElementById("sequencer-panel");if(!panel)return;
const $=id=>document.getElementById("seq-"+id),MAX_NOTES=6000,MAX_BEATS=1024,ROW=18;
const colors=["#7c3aed","#0e7490","#15803d","#b45309","#be185d","#2563eb"];
const prefix="tasto-sequencer-v1:"+panel.dataset.userId;
const clone=x=>JSON.parse(JSON.stringify(x));
const uid=()=>window.crypto?.randomUUID?.()||Date.now().toString(36)+Math.random().toString(36).slice(2);
const clamp=(v,a,b)=>Math.min(b,Math.max(a,v));
const num=(v,d)=>Number.isFinite(Number(v))?Number(v):d;
const blankTrack=()=>({name:"Piano",program:0,mute:false,notes:[]});
const blank=()=>({name:"Untitled",bpm:120,bars:8,tracks:[blankTrack()]});
let project=blank(),trackIndex=0,selected=null,undo=[],redo=[],savedId=null,dirty=false;
let zoom=64,step=.25,position=0,playing=false,context=null,voices=[],started=0,playFrom=0,raf=0,drag=null;
let scheduleTimer=null,playRequest=0,suppressGridClick=false,master=null;
const nameOf=n=>["C","C#","D","D#","E","F","F#","G","G#","A","A#","B"][n%12]+(Math.floor(n/12)-1);
const current=()=>project.tracks[trackIndex];
const allNotes=()=>project.tracks.reduce((s,t)=>s+t.notes.length,0);
const status=m=>{$("status").textContent=m;};
const safeJson=(key,fallback)=>{try{return JSON.parse(localStorage.getItem(key)||"null")||fallback;}catch{return fallback;}};
const saved=()=>{const p=safeJson(prefix+":projects",[]);return Array.isArray(p)?p:[];};
function normalize(p){
 if(!p||!Array.isArray(p.tracks)||!p.tracks.length)throw Error("Invalid project.");
 if(p.tracks.length>32)throw Error("This editor supports up to 32 tracks.");
 let count=0,end=0;
 const tracks=p.tracks.map(t=>({name:String(t.name||"Track").slice(0,60),program:clamp(Math.round(num(t.program,0)),0,127),mute:!!t.mute,notes:(Array.isArray(t.notes)?t.notes:[]).map(n=>{
 if(++count>MAX_NOTES)throw Error("Maximum "+MAX_NOTES+" notes per project.");
 const beat=Math.max(0,num(n.beat,0)),duration=Math.max(.03125,num(n.duration,1));
 if(beat+duration>MAX_BEATS+.00001)throw Error("Maximum sequence length is 256 bars.");
 end=Math.max(end,beat+duration);
 return {id:uid(),midi:clamp(Math.round(num(n.midi,60)),0,127),beat,duration,velocity:clamp(num(n.velocity,.7),1/127,1)};
 })}));
 return {name:String(p.name||"Untitled").slice(0,80),bpm:clamp(num(p.bpm,120),30,300),bars:clamp(Math.max(Math.ceil(end/4),Math.round(num(p.bars,8))),1,256),tracks};
}
function draft(){try{localStorage.setItem(prefix+":draft",JSON.stringify({project,savedId}));$("save-status").textContent=dirty?"Draft saved on this browser":"Saved on this browser";}catch{$("save-status").textContent="Browser storage unavailable — export MIDI to keep changes";}}
function checkpoint(){stop();undo.push(clone(project));if(undo.length>40)undo.shift();redo=[];dirty=true;}
function changed(){dirty=true;render();draft();}
function restore(p){project=p;trackIndex=clamp(trackIndex,0,project.tracks.length-1);selected=null;position=0;changed();}
function load(p,id=null){const v=normalize(p);checkpoint();project=v;trackIndex=0;selected=null;savedId=id;position=0;dirty=false;render();draft();$("roll").scrollLeft=0;scrollPitch();}
function snap(v){return Math.round(v/step)*step;}
function option(el,val,label){const o=document.createElement("option");o.value=val;o.textContent=label;el.append(o);}
function refreshSaved(){const v=$("saved").value;$("saved").replaceChildren();option($("saved"),"","Choose project");saved().forEach(p=>option($("saved"),p.id,p.project.name));$("saved").value=savedId||v;}
function render(){
 const t=current();if(!t)return;
 $("name").value=project.name;$("bpm").value=project.bpm;$("bars").value=project.bars;
 $("track").replaceChildren();project.tracks.forEach((tr,i)=>option($("track"),i,tr.name+(tr.mute?" (muted)":"")));$("track").value=trackIndex;
 $("track-name").value=t.name;$("program").value=t.program;$("mute").checked=t.mute;
 $("remove-track").disabled=project.tracks.length===1;$("undo").disabled=!undo.length;$("redo").disabled=!redo.length;
 const grid=$("grid");grid.style.setProperty("--seq-width",project.bars*4*zoom+"px");grid.style.setProperty("--seq-height",128*ROW+"px");grid.style.setProperty("--seq-bar",4*zoom+"px");grid.style.setProperty("--seq-step",step*zoom+"px");
 $("ruler").replaceChildren();for(let i=0;i<project.bars;i++){const b=document.createElement("span");b.className="seq-bar";b.style.left=i*4*zoom+"px";b.style.width=4*zoom+"px";b.textContent=i+1;$("ruler").append(b);}
 const frag=document.createDocumentFragment();
 project.tracks.forEach((tr,i)=>tr.notes.forEach(n=>{
 const b=document.createElement("button");b.type="button";b.className="seq-note"+(i!==trackIndex?" is-ghost":"")+(i===trackIndex&&selected===n.id?" is-selected":"");
 b.style.left=n.beat*zoom+"px";b.style.top=(127-n.midi)*ROW+1+"px";b.style.width=Math.max(3,n.duration*zoom-1)+"px";b.style.setProperty("--seq-note-color",colors[i%colors.length]);b.textContent=nameOf(n.midi);b.dataset.note=n.id;b.dataset.track=i;b.setAttribute("aria-label",nameOf(n.midi)+", beat "+Number(n.beat.toFixed(3))+", duration "+Number(n.duration.toFixed(3)));
 if(i!==trackIndex){b.tabIndex=-1;b.setAttribute("aria-hidden","true");}else{b.tabIndex=-1;const edge=document.createElement("span");edge.className="seq-note-edge";b.append(edge);}
 frag.append(b);
 }));
 $("notes").replaceChildren(frag);
 $("selected").replaceChildren();option($("selected"),"","Select a note");t.notes.slice().sort((a,b)=>a.beat-b.beat||a.midi-b.midi).forEach(n=>option($("selected"),n.id,nameOf(n.midi)+" · beat "+Number(n.beat.toFixed(3))));$("selected").value=selected||"";
 const n=t.notes.find(x=>x.id===selected);
 if(n){$("pitch").value=n.midi;$("beat").value=Number(n.beat.toFixed(4));$("duration").value=Number(n.duration.toFixed(4));$("velocity").value=Math.round(n.velocity*127);}
 $("apply-note").disabled=!n;$("delete-note").disabled=!n;
 $("export").disabled=!allNotes();$("practice").disabled=!allNotes();$("play").disabled=!allNotes();
 drawPosition();
}
function drawPosition(){ $("playhead").style.left=position*zoom+"px";$("position").textContent=(Math.floor(position/4)+1)+"."+(Math.floor(position%4)+1); }
function scrollPitch(){const notes=project.tracks.flatMap(t=>t.notes);const m=notes.length?notes.reduce((s,n)=>s+n.midi,0)/notes.length:64;$("roll").scrollTop=Math.max(0,(127-m)*ROW-$("roll").clientHeight/2);}
async function audio(){
 if(!context||context.state==="closed"){
   const C=window.AudioContext||window.webkitAudioContext;if(!C)throw Error("Web Audio is not supported.");
   context=new C();master=context.createGain();master.gain.value=Number($("volume").value)/100;
   const limiter=context.createDynamicsCompressor();limiter.threshold.value=-12;limiter.ratio.value=8;
   master.connect(limiter);limiter.connect(context.destination);
 }
 if(context.state!=="running")await context.resume();
 if(context.state!=="running")throw Error("Audio is not running. Press Play again and check browser sound permissions.");
 return context;
}
function sound(n,when,duration,volume=.12){
 if(!context||!master)return;
 when=Math.max(context.currentTime,when);duration=Math.max(.04,duration);
 const osc=context.createOscillator(),gain=context.createGain();osc.type="triangle";osc.frequency.value=440*Math.pow(2,(n.midi-69)/12);
 gain.gain.setValueAtTime(0,when);
 gain.gain.linearRampToValueAtTime(Math.max(.0011,volume*n.velocity),when+.008);
 gain.gain.exponentialRampToValueAtTime(.001,when+duration);
 osc.connect(gain);gain.connect(master);osc.start(when);osc.stop(when+duration+.02);
 voices.push(osc);osc.onended=()=>{osc.disconnect();gain.disconnect();voices=voices.filter(v=>v!==osc);};
}
async function audition(midi){try{await audio();if(!playing&&!panel.hidden)sound({midi,velocity:.65},context.currentTime+.01,.19,.14);}catch(e){status(e.message);}}
function stop(reset=false){
 playRequest++;playing=false;clearInterval(scheduleTimer);scheduleTimer=null;cancelAnimationFrame(raf);
 voices.splice(0).forEach(v=>{try{v.stop();}catch{}});
 $("play").textContent="Play";if(reset)position=0;drawPosition();
}
async function play(){
 if(playing){stop();status("Paused. Press Play to resume or Stop to return to the beginning.");return;}
 stop();const request=playRequest;
 try{
   await audio();if(panel.hidden||request!==playRequest)return;
   const notes=project.tracks.filter(t=>!t.mute).flatMap(t=>t.notes).filter(n=>Number.isFinite(n.beat)&&Number.isFinite(n.duration)&&n.duration>0).sort((a,b)=>a.beat-b.beat);
   if(!notes.length){status("Add or unmute notes first.");return;}
   const end=Math.max(...notes.map(n=>n.beat+n.duration));
   if(position>=end)position=0;
   const spb=60/project.bpm;playFrom=position;started=context.currentTime+.07;
   const queue=notes.filter(n=>n.beat+n.duration>playFrom);
   let next=0;playing=true;$("play").textContent="Pause";
   status("Playing "+notes.length+" notes · "+project.bpm.toFixed(1)+" BPM");
   // Schedule just the next 150 ms, not thousands of future audio nodes.
   function schedule(){
      if(!playing||request!==playRequest)return;
      try{
        const now=context.currentTime,horizon=now+.15;
        while(next<queue.length){
          const n=queue[next],begin=started+(Math.max(n.beat,playFrom)-playFrom)*spb;
          if(begin>horizon)break;
          next++;
          const finish=started+(n.beat+n.duration-playFrom)*spb;
          if(finish<=now)continue;
          const when=Math.max(now+.002,begin);
          sound(n,when,Math.max(.04,finish-when),.18);
        }
      }catch(e){stop();status("Playback failed: "+e.message);}
   }
   function tick(){
     if(!playing||request!==playRequest)return;
     position=Math.max(playFrom,playFrom+(context.currentTime-started)/spb);
     if(position>=end){stop(true);status("Playback finished.");return;}
     drawPosition();const roll=$("roll"),x=position*zoom;
     if(x>roll.scrollLeft+roll.clientWidth-90||x<roll.scrollLeft)roll.scrollLeft=Math.max(0,x-100);
     raf=requestAnimationFrame(tick);
   }
   schedule();if(!playing)return;scheduleTimer=setInterval(schedule,25);tick();
 }catch(e){if(request===playRequest){stop();status("Playback failed: "+e.message);}}
}
function add(n){if(allNotes()>=MAX_NOTES){status("Note limit reached.");return;}checkpoint();n.id=uid();current().notes.push(n);selected=n.id;project.bars=Math.max(project.bars,Math.ceil((n.beat+n.duration)/4));changed();audition(n.midi);}
function noteFromFields(){const beat=clamp(num($("beat").value,0),0,MAX_BEATS-.03125);return {midi:clamp(Math.round(num($("pitch").value,60)),0,127),beat,duration:clamp(num($("duration").value,1),.03125,MAX_BEATS-beat),velocity:clamp(num($("velocity").value,90),1,127)/127};}
function select(id){selected=id;render();}
function removeNote(){const t=current();if(!t.notes.some(n=>n.id===selected))return;checkpoint();t.notes=t.notes.filter(n=>n.id!==selected);selected=null;changed();}
function midiCtor(){const C=window.Midi||window.TonejsMidi?.Midi;if(!C)throw Error("MIDI library is not loaded. Refresh the page.");return C;}
function midiFile(){
 const C=midiCtor(),m=new C();m.name=project.name;m.header.setTempo(project.bpm);
 for(const t of project.tracks){const tr=m.addTrack();tr.name=t.name;tr.instrument.number=t.program;t.notes.forEach(n=>tr.addNote({midi:n.midi,ticks:Math.round(n.beat*m.header.ppq),durationTicks:Math.max(1,Math.round(n.duration*m.header.ppq)),velocity:n.velocity}));}
 return new File([m.toArray()],(project.name.replace(/[^\p{L}\p{N} _.-]/gu,"_")||"sequence")+".mid",{type:"audio/midi"});
}
async function replaceOkay(){return !dirty||await PSMModal.confirm({title:"Replace current project?",message:"Your current draft will be replaced. Save the project first if you want to keep it.",confirmText:"Replace"});}
$("new").onclick=async()=>{if(await replaceOkay())load(blank());};
$("save").onclick=()=>{try{const list=saved();const id=savedId||uid();const item={id,project:clone(project)};const i=list.findIndex(p=>p.id===id);if(i>=0)list[i]=item;else{if(list.length>=20)throw Error("Maximum 20 saved projects. Delete one first.");list.push(item);}localStorage.setItem(prefix+":projects",JSON.stringify(list));savedId=id;dirty=false;refreshSaved();draft();status("Project saved on this browser.");}catch(e){status("Save failed: "+e.message);}};
$("open").onclick=async()=>{const p=saved().find(x=>x.id===$("saved").value);if(!p){status("Choose a saved project.");return;}if(await replaceOkay())try{load(p.project,p.id);}catch(e){status(e.message);}};
$("delete-project").onclick=async()=>{const id=$("saved").value;if(!id)return;if(!await PSMModal.confirm({title:"Delete saved project?",message:"This removes its saved copy from this browser.",danger:true}))return;try{localStorage.setItem(prefix+":projects",JSON.stringify(saved().filter(p=>p.id!==id)));if(savedId===id)savedId=null;refreshSaved();draft();}catch(e){status(e.message);}};
$("import").onchange=async e=>{const file=e.target.files[0];e.target.value="";if(!file||!await replaceOkay())return;try{if(file.size>8*1024*1024)throw Error("MIDI file is too large (8 MB maximum).");const C=midiCtor(),m=new C(await file.arrayBuffer());const ppq=m.header.ppq||480;const tracks=m.tracks.filter(t=>t.notes.length).map(t=>({name:t.name||t.instrument.name,program:t.instrument.number,notes:t.notes.map(n=>({midi:n.midi,beat:n.ticks/ppq,duration:n.durationTicks/ppq,velocity:n.velocity}))}));load({name:file.name.replace(/\.midi?$/i,""),bpm:m.header.tempos?.[0]?.bpm||120,bars:8,tracks:tracks.length?tracks:[blankTrack()]});status("Imported "+allNotes()+" notes across "+project.tracks.length+" tracks · "+project.bpm.toFixed(1)+" BPM. Press Play to listen.");}catch(err){status("Import failed: "+err.message);}};
$("copy").onclick=async()=>{if(await replaceOkay())window.dispatchEvent(new CustomEvent("psm:sequencer-copy-request"));};
window.addEventListener("psm:sequencer-copy-response",e=>{try{const p=e.detail;if(!p?.tracks?.some(t=>t.notes.length)){status("Load a song in Practice first.");return;}load({...p,bars:8});status("Copied loaded song. Original library piece is unchanged.");}catch(err){status(err.message);}});
$("export").onclick=()=>{try{const file=midiFile(),url=URL.createObjectURL(file),a=document.createElement("a");a.href=url;a.download=file.name;document.body.append(a);a.click();a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);status("MIDI exported.");}catch(e){status(e.message);}};
$("practice").onclick=()=>{try{stop();window.dispatchEvent(new CustomEvent("psm:sequencer-practice",{detail:{file:midiFile()}}));}catch(e){status(e.message);}};
$("play").onclick=play;$("stop").onclick=()=>{stop(true);$("roll").scrollLeft=0;status("Stopped.");};
$("volume").oninput=()=>{if(master)master.gain.setTargetAtTime(Number($("volume").value)/100,context.currentTime,.015);};
$("undo").onclick=()=>{if(!undo.length)return;stop();redo.push(clone(project));restore(undo.pop());};
$("redo").onclick=()=>{if(!redo.length)return;stop();undo.push(clone(project));restore(redo.pop());};
$("name").onchange=e=>{checkpoint();project.name=e.target.value.trim().slice(0,80)||"Untitled";changed();};
$("bpm").onchange=e=>{checkpoint();project.bpm=clamp(num(e.target.value,120),30,300);changed();};
$("bars").onchange=e=>{checkpoint();const end=Math.max(0,...project.tracks.flatMap(t=>t.notes.map(n=>n.beat+n.duration)));project.bars=clamp(Math.max(Math.ceil(end/4),Math.round(num(e.target.value,8))),1,256);position=Math.min(position,project.bars*4);changed();};
$("snap").onchange=e=>{step=Number(e.target.value);render();};
const zoomLevels=[16,24,32,40,48,64,80,100,128,160,200];
function setZoom(value){
 if(drag)return;
 const roll=$("roll"),visibleWidth=Math.max(0,roll.clientWidth-58);
 const centerBeat=(roll.scrollLeft+visibleWidth/2)/zoom;
 zoom=value; $("zoom").value=String(zoom);render();
 roll.scrollLeft=Math.max(0,centerBeat*zoom-visibleWidth/2);
}
function zoomBy(direction){
 const i=zoomLevels.indexOf(zoom);
 setZoom(zoomLevels[clamp(i+direction,0,zoomLevels.length-1)]);
}
$("zoom").onchange=e=>setZoom(Number(e.target.value));
$("track").onchange=e=>{trackIndex=Number(e.target.value);selected=null;render();};
$("track-name").onchange=e=>{checkpoint();current().name=e.target.value.trim().slice(0,60)||"Track";changed();};
$("program").onchange=e=>{checkpoint();current().program=Number(e.target.value);changed();};
$("mute").onchange=e=>{checkpoint();current().mute=e.target.checked;changed();};
$("add-track").onclick=()=>{if(project.tracks.length>=32){status("Maximum 32 tracks.");return;}checkpoint();project.tracks.push({...blankTrack(),name:"Track "+(project.tracks.length+1)});trackIndex=project.tracks.length-1;selected=null;changed();};
$("remove-track").onclick=async()=>{if(project.tracks.length<=1)return;if(!await PSMModal.confirm({title:"Remove track?",message:"Its notes will be removed. You can undo this.",danger:true}))return;checkpoint();project.tracks.splice(trackIndex,1);trackIndex=clamp(trackIndex,0,project.tracks.length-1);selected=null;changed();};
$("quantize").onclick=()=>{checkpoint();current().notes.forEach(n=>n.beat=clamp(snap(n.beat),0,MAX_BEATS-n.duration));project.bars=Math.max(project.bars,Math.ceil(Math.max(0,...current().notes.map(n=>n.beat+n.duration))/4));changed();};
$("selected").onchange=e=>select(e.target.value||null);
$("add-note").onclick=()=>add(noteFromFields());
$("apply-note").onclick=()=>{const n=current().notes.find(x=>x.id===selected);if(!n)return;checkpoint();Object.assign(n,noteFromFields());project.bars=Math.max(project.bars,Math.ceil((n.beat+n.duration)/4));changed();};
$("delete-note").onclick=removeNote;
$("ruler").onclick=e=>{stop();position=clamp(snap((e.clientX-$("ruler").getBoundingClientRect().left)/zoom),0,project.bars*4);drawPosition();};
$("lanes").addEventListener("pointerdown",e=>{
 if(e.button!==0)return;suppressGridClick=false;const b=e.target.closest(".seq-note");
 if(b&&Number(b.dataset.track)===trackIndex){
   const n=current().notes.find(x=>x.id===b.dataset.note);if(!n)return;e.preventDefault();stop();selected=n.id;
   drag={n,b,old:clone(n),before:clone(project),x:e.clientX,y:e.clientY,resize:e.target.classList.contains("seq-note-edge"),moved:false};
   b.setPointerCapture(e.pointerId);return;
 }
 if(e.pointerType==="touch")return; // touch scroll is preserved; tap draws via click below
});
$("lanes").addEventListener("click",e=>{
 if(suppressGridClick){suppressGridClick=false;return;}if(e.target.closest(".seq-note")||drag)return;const r=$("lanes").getBoundingClientRect(),beat=clamp(snap((e.clientX-r.left)/zoom),0,project.bars*4-step),midi=clamp(127-Math.floor((e.clientY-r.top)/ROW),0,127);
 add({midi,beat,duration:Math.min(Number($("length").value),MAX_BEATS-beat),velocity:90/127});
});
$("lanes").addEventListener("pointermove",e=>{
 if(!drag)return;const d=drag,dx=e.clientX-d.x,dy=e.clientY-d.y;if(!d.moved&&Math.abs(dx)+Math.abs(dy)<3)return;d.moved=true;
 if(d.resize)d.n.duration=clamp(snap(d.old.duration+dx/zoom),step,MAX_BEATS-d.n.beat);
 else{d.n.beat=clamp(snap(d.old.beat+dx/zoom),0,MAX_BEATS-d.n.duration);d.n.midi=clamp(d.old.midi-Math.round(dy/ROW),0,127);}
 d.b.style.left=d.n.beat*zoom+"px";d.b.style.top=(127-d.n.midi)*ROW+1+"px";d.b.style.width=Math.max(3,d.n.duration*zoom-1)+"px";
});
function finishDrag(cancel){
 if(!drag)return;const d=drag;drag=null;suppressGridClick=true;
 if(cancel){Object.assign(d.n,d.old);render();return;}
 if(!d.moved){
   // Left-click selects; the context-menu handler owns deletion.
   selected=d.n.id;render();audition(d.n.midi);return;
 }
 undo.push(d.before);if(undo.length>40)undo.shift();redo=[];
 project.bars=Math.max(project.bars,Math.ceil((d.n.beat+d.n.duration)/4));dirty=true;render();draft();audition(d.n.midi);
}
$("roll").addEventListener("contextmenu",e=>{
 e.preventDefault();
 const note=e.target.closest(".seq-note");
 if(drag||!note||Number(note.dataset.track)!==trackIndex)return;
 selected=note.dataset.note;removeNote();status("Note deleted. Undo to restore it.");
});
$("lanes").addEventListener("pointerup",()=>finishDrag(false));$("lanes").addEventListener("pointercancel",()=>finishDrag(true));$("lanes").addEventListener("lostpointercapture",()=>{if(drag)finishDrag(true);});
window.addEventListener("keydown",e=>{
 if(panel.hidden)return;
 if((e.ctrlKey||e.metaKey)&&!e.altKey){
   const plus=e.key==="+"||e.key==="="||e.code==="NumpadAdd";
   const minus=e.key==="-"||e.key==="_"||e.code==="NumpadSubtract";
   if(plus||minus){e.preventDefault();zoomBy(plus?1:-1);return;}
   if(e.key==="0"||e.code==="Numpad0"){e.preventDefault();setZoom(64);return;}
 }
 if(/^(INPUT|SELECT|TEXTAREA)$/.test(e.target.tagName)||e.target.isContentEditable)return;
 if(e.key==="Delete"){e.preventDefault();removeNote();}
 else if((e.ctrlKey||e.metaKey)&&e.key.toLowerCase()==="z"){e.preventDefault();(e.shiftKey?$("redo"):$("undo")).click();}
},{capture:true});
window.addEventListener("psm:piano-mode",e=>{if(e.detail.mode!=="sequencer")stop();else requestAnimationFrame(()=>{render();if(!$("roll").dataset.positioned){scrollPitch();$("roll").dataset.positioned="1";}});});
window.addEventListener("pagehide",()=>{stop();draft();});
for(let n=127;n>=0;n--){const b=document.createElement("button");b.type="button";b.className="seq-key"+(nameOf(n).includes("#")?" is-black":"");b.textContent=nameOf(n);b.tabIndex=-1;b.onclick=()=>{ $("pitch").value=n;audition(n); };$("keys").append(b);}
const instruments=["Acoustic Grand Piano","Bright Piano","Electric Grand Piano","Honky-tonk Piano","Electric Piano 1","Electric Piano 2","Harpsichord","Clavinet"];
for(let i=0;i<128;i++)option($("program"),i,instruments[i]||"GM program "+(i+1));
try{const d=safeJson(prefix+":draft",null);if(d?.project){project=normalize(d.project);savedId=d.savedId||null;dirty=true;}}catch{}
refreshSaved();render();if(!panel.hidden)requestAnimationFrame(scrollPitch);
})();
