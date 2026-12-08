/* Tasto piano-roll editor. All project data stays on this browser until exported. */
(function(){
"use strict";
const panel=document.getElementById("sequencer-panel");if(!panel)return;
const $=id=>document.getElementById("seq-"+id),MAX_NOTES=6000,MAX_BEATS=1024,ROW=18;
// General MIDI program numbers remain in the project; colours identify instruments, not tracks.
const instrumentNames=["Acoustic Grand Piano","Bright Acoustic Piano","Electric Grand Piano","Honky-tonk Piano","Electric Piano 1","Electric Piano 2","Harpsichord","Clavinet","Celesta","Glockenspiel","Music Box","Vibraphone","Marimba","Xylophone","Tubular Bells","Dulcimer","Drawbar Organ","Percussive Organ","Rock Organ","Church Organ","Reed Organ","Accordion","Harmonica","Tango Accordion","Nylon Guitar","Steel Guitar","Jazz Guitar","Clean Electric Guitar","Muted Guitar","Overdriven Guitar","Distortion Guitar","Guitar Harmonics","Acoustic Bass","Finger Bass","Pick Bass","Fretless Bass","Slap Bass 1","Slap Bass 2","Synth Bass 1","Synth Bass 2","Violin","Viola","Cello","Contrabass","Tremolo Strings","Pizzicato Strings","Orchestral Harp","Timpani","String Ensemble 1","String Ensemble 2","Synth Strings 1","Synth Strings 2","Choir Aahs","Voice Oohs","Synth Voice","Orchestra Hit","Trumpet","Trombone","Tuba","Muted Trumpet","French Horn","Brass Section","Synth Brass 1","Synth Brass 2","Soprano Sax","Alto Sax","Tenor Sax","Baritone Sax","Oboe","English Horn","Bassoon","Clarinet","Piccolo","Flute","Recorder","Pan Flute","Blown Bottle","Shakuhachi","Whistle","Ocarina","Square Lead","Saw Lead","Calliope Lead","Chiff Lead","Charang Lead","Voice Lead","Fifths Lead","Bass + Lead","New Age Pad","Warm Pad","Polysynth Pad","Choir Pad","Bowed Pad","Metallic Pad","Halo Pad","Sweep Pad","Rain FX","Soundtrack FX","Crystal FX","Atmosphere FX","Brightness FX","Goblins FX","Echoes FX","Sci-fi FX","Sitar","Banjo","Shamisen","Koto","Kalimba","Bagpipe","Fiddle","Shanai","Tinkle Bell","Agogo","Steel Drums","Woodblock","Taiko Drum","Melodic Tom","Synth Drum","Reverse Cymbal","Guitar Fret Noise","Breath Noise","Seashore","Bird Tweet","Telephone Ring","Helicopter","Applause","Gunshot","Drum Kit"];
const instrumentName=p=>instrumentNames[p]||"Instrument "+p;
const featured=[0,4,10,12,19,24,27,30,33,38,40,42,48,56,65,73,80,81,89,104,114,128];
const featuredColors=["#7c3aed","#2563eb","#0e7490","#0f766e","#475569","#b45309","#15803d","#be123c","#92400e","#4338ca","#db2777","#9333ea","#a21caf","#c2410c","#0369a1","#047857","#4f46e5","#be185d","#6d28d9","#a16207","#087f8c","#dc2626"];
function instrumentColor(p){const i=featured.indexOf(p);return i>=0?featuredColors[i]:"hsl("+Math.round((p*137.508)%360)+" 65% 39%)";}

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
 const tracks=p.tracks.map(t=>({name:String(t.name||"Track").slice(0,60),program:clamp(Math.round(num(t.program,0)),0,128),mute:!!t.mute,notes:(Array.isArray(t.notes)?t.notes:[]).map(n=>{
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
 $("program").value=t.program;
 $("mute").checked=project.tracks.filter(tr=>tr.program===t.program).every(tr=>tr.mute);
 $("instrument-swatch").style.background=instrumentColor(t.program);
 $("instrument-palette").replaceChildren();
 const used=[...new Set(project.tracks.filter(tr=>tr.notes.length||tr.program===t.program).map(tr=>tr.program))];
 used.forEach(program=>{
   const b=document.createElement("button");b.type="button";b.className="seq-instrument-chip";b.style.setProperty("--instrument-color",instrumentColor(program));
   b.setAttribute("aria-pressed",String(program===t.program));b.textContent=instrumentName(program);
   if(project.tracks.filter(tr=>tr.program===program).every(tr=>tr.mute))b.textContent+=" (muted)";
   b.onclick=()=>chooseInstrument(program);$("instrument-palette").append(b);
 });
 $("undo").disabled=!undo.length;$("redo").disabled=!redo.length;
 const grid=$("grid");grid.style.setProperty("--seq-width",project.bars*4*zoom+"px");grid.style.setProperty("--seq-height",128*ROW+"px");grid.style.setProperty("--seq-bar",4*zoom+"px");grid.style.setProperty("--seq-step",step*zoom+"px");
 $("ruler").replaceChildren();for(let i=0;i<project.bars;i++){const b=document.createElement("span");b.className="seq-bar";b.style.left=i*4*zoom+"px";b.style.width=4*zoom+"px";b.textContent=i+1;$("ruler").append(b);}
 const frag=document.createDocumentFragment();
 project.tracks.forEach((tr,i)=>tr.notes.forEach(n=>{
 const b=document.createElement("button");b.type="button";b.className="seq-note"+(tr.mute?" is-muted":"")+(i===trackIndex&&selected===n.id?" is-selected":"");
 b.style.left=n.beat*zoom+"px";b.style.top=(127-n.midi)*ROW+1+"px";b.style.width=Math.max(3,n.duration*zoom-1)+"px";b.style.setProperty("--seq-note-color",instrumentColor(tr.program));b.textContent=nameOf(n.midi);b.dataset.note=n.id;b.dataset.track=i;b.title=instrumentName(tr.program)+" · "+nameOf(n.midi);b.setAttribute("aria-label",instrumentName(tr.program)+", "+nameOf(n.midi)+", beat "+Number(n.beat.toFixed(3))+", duration "+Number(n.duration.toFixed(3)));
 b.tabIndex=-1;const edge=document.createElement("span");edge.className="seq-note-edge";b.append(edge);
 frag.append(b);
 }));
 $("notes").replaceChildren(frag);
 $("selected").replaceChildren();option($("selected"),"","Select a note");project.tracks.flatMap((tr,i)=>tr.notes.map(n=>({n,i,program:tr.program}))).sort((a,b)=>a.n.beat-b.n.beat||a.n.midi-b.n.midi).forEach(({n,program})=>option($("selected"),n.id,instrumentName(program)+" · "+nameOf(n.midi)+" · beat "+Number(n.beat.toFixed(3))));$("selected").value=selected||"";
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
// Lightweight procedural instrument voices: no external soundfont downloads.
let noiseBuffer=null;
function sound(n,when,duration,volume=.12,program=0){
 if(!context||!master)return;
 when=Math.max(context.currentTime,when);duration=Math.max(.04,duration);
 const freq=440*Math.pow(2,(n.midi-69)/12);
 const family=Math.floor(program/8);
 const amp=Math.max(.0011,volume*n.velocity);
 function voice(wave,mult,weight,attack,decay,sustain,release,cutoff=0){
   const osc=context.createOscillator(),gain=context.createGain();
   osc.type=wave;osc.frequency.value=freq*mult;
   const peak=when+Math.min(attack,duration*.4),fall=Math.min(when+duration,peak+decay),end=when+duration+release;
   gain.gain.setValueAtTime(.0001,when);gain.gain.linearRampToValueAtTime(Math.max(.0002,amp*weight),peak);
   gain.gain.exponentialRampToValueAtTime(Math.max(.0001,amp*weight*sustain),Math.max(peak+.001,fall));
   gain.gain.setValueAtTime(Math.max(.0001,amp*weight*sustain),when+duration);
   gain.gain.exponentialRampToValueAtTime(.0001,end);
   let filter=null;
   if(cutoff){filter=context.createBiquadFilter();filter.type="lowpass";filter.frequency.value=Math.min(cutoff,context.sampleRate/2-100);osc.connect(filter);filter.connect(gain);}else osc.connect(gain);
   gain.connect(master);osc.start(when);osc.stop(end+.01);voices.push(osc);
   osc.onended=()=>{osc.disconnect();filter?.disconnect();gain.disconnect();voices=voices.filter(v=>v!==osc);};
 }
 if(program===128){
   // GM percussion pitches: kick, snare, hats and other percussion.
   const kick=n.midi===35||n.midi===36||n.midi===41||n.midi===43||n.midi===45||n.midi===47||n.midi===48||n.midi===50;
   const hat=[42,44,46,49,51,52,55,57,59].includes(n.midi);
   const length=kick?.19:hat?(n.midi===46?.35:.08):.16;
   const gain=context.createGain();let source,filter=null;
   if(kick){source=context.createOscillator();source.type="sine";source.frequency.setValueAtTime(n.midi<37?135:freq,when);source.frequency.exponentialRampToValueAtTime(n.midi<37?45:Math.max(35,freq*.4),when+length);}
   else{if(!noiseBuffer){noiseBuffer=context.createBuffer(1,Math.ceil(context.sampleRate*.5),context.sampleRate);const data=noiseBuffer.getChannelData(0);for(let i=0;i<data.length;i++)data[i]=Math.random()*2-1;}source=context.createBufferSource();source.buffer=noiseBuffer;filter=context.createBiquadFilter();filter.type=hat?"highpass":"bandpass";filter.frequency.value=hat?6500:1400;source.connect(filter);filter.connect(gain);}
   if(!filter)source.connect(gain);
   gain.gain.setValueAtTime(amp*(kick?1.4:.8),when);gain.gain.exponentialRampToValueAtTime(.0001,when+length);gain.connect(master);source.start(when);source.stop(when+length+.01);voices.push(source);source.onended=()=>{source.disconnect();filter?.disconnect();gain.disconnect();voices=voices.filter(v=>v!==source);};return;
 }
 if(family===0){voice("triangle",1,.85,.008,.22,.16,.12);voice("sine",program===4||program===5?2:3,.23,.003,.12,.03,.06);}
 else if(family===1){voice("sine",1,.85,.004,.35,.08,.18);voice("sine",2.76,.25,.003,.23,.015,.12);}
 else if(family===2){voice("sine",1,.65,.016,.1,.85,.09);voice("sine",2,.3,.012,.1,.75,.09);voice("triangle",3,.18,.01,.1,.7,.08);}
 else if(family===3){voice(program>=29?"sawtooth":"triangle",1,.8,.004,.15,.12,.1,program>=29?2400:3600);voice("sine",2,.22,.003,.12,.03,.08);}
 else if(family===4){voice(program>=38?"square":"triangle",1,.8,.012,.15,.55,.08,900);voice("sine",.5,.32,.015,.12,.55,.08);}
 else if(family===5||family===6){const pluck=program===45||program===46;voice("sawtooth",1,.5,pluck?.005:.08,.2,pluck?.08:.7,.16,2400);voice("triangle",1.003,.38,.07,.15,.68,.18);}
 else if(family===7){voice("sawtooth",1,.68,.04,.12,.75,.12,2600);voice("triangle",2,.22,.035,.12,.65,.1);}
 else if(family===8){voice(program===71?"square":"sawtooth",1,.6,.025,.1,.7,.1,1700);voice("sine",1,.35,.03,.1,.65,.12);}
 else if(family===9){voice("sine",1,.85,.04,.08,.8,.1);voice("triangle",2,.12,.03,.1,.4,.08);}
 else if(family===10){voice(program===80?"square":"sawtooth",1,.72,.008,.12,.7,.08,3800);}
 else if(family===11||family===12){voice("sine",1,.55,.15,.25,.8,.3);voice("triangle",1.004,.38,.2,.25,.65,.35);}
 else if(family===13||family===14){voice("triangle",1,.75,.004,.25,.1,.15);voice("sine",2.4,.22,.004,.16,.03,.1);}
 else{voice("triangle",1,.7,.035,.12,.45,.15);voice("sine",1.5,.2,.04,.1,.25,.1);}
}
async function audition(midi){const program=current().program;if(current().mute)return;try{await audio();if(!playing&&!panel.hidden)sound({midi,velocity:.65},context.currentTime+.01,.23,.14,program);}catch(e){status(e.message);}}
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
   const notes=project.tracks.filter(t=>!t.mute).flatMap(t=>t.notes.map(n=>({...n,program:t.program}))).filter(n=>Number.isFinite(n.beat)&&Number.isFinite(n.duration)&&n.duration>0).sort((a,b)=>a.beat-b.beat);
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
          sound(n,when,Math.max(.04,finish-when),.13,n.program);
        }
      }catch(e){stop();status("Playback failed: "+e.message);}
   }
   function tick(){
     if(!playing||request!==playRequest)return;
     position=Math.max(playFrom,playFrom+(context.currentTime-started)/spb);
     if(position>=end){
       const loop=$("loop").checked;
       stop(true);$("roll").scrollLeft=0;
       if(loop&&!panel.hidden){play();}else status("Playback finished.");
       return;
     }
     drawPosition();const roll=$("roll"),x=position*zoom;
     if(x>roll.scrollLeft+roll.clientWidth-90||x<roll.scrollLeft)roll.scrollLeft=Math.max(0,x-100);
     raf=requestAnimationFrame(tick);
   }
   schedule();if(!playing)return;scheduleTimer=setInterval(schedule,25);tick();
 }catch(e){if(request===playRequest){stop();status("Playback failed: "+e.message);}}
}
function add(n){if(allNotes()>=MAX_NOTES){status("Note limit reached.");return;}checkpoint();n.id=uid();current().notes.push(n);selected=n.id;project.bars=Math.max(project.bars,Math.ceil((n.beat+n.duration)/4));changed();audition(n.midi);}
function noteFromFields(){const beat=clamp(num($("beat").value,0),0,MAX_BEATS-.03125);return {midi:clamp(Math.round(num($("pitch").value,60)),0,127),beat,duration:clamp(num($("duration").value,1),.03125,MAX_BEATS-beat),velocity:clamp(num($("velocity").value,90),1,127)/127};}
function select(id){const i=project.tracks.findIndex(t=>t.notes.some(n=>n.id===id));if(i>=0)trackIndex=i;selected=id;render();}
function chooseInstrument(program){
 if(drag)return;
 const i=project.tracks.findIndex(t=>t.program===program);
 if(i>=0){trackIndex=i;selected=null;render();return;}
 const empty=project.tracks.findIndex(t=>!t.notes.length);
 if(empty<0&&project.tracks.length>=32){status("Maximum 32 instrument layers.");render();return;}
 checkpoint();
 const layer={name:instrumentName(program),program,mute:false,notes:[]};
 if(empty>=0){project.tracks[empty]=layer;trackIndex=empty;}
 else{project.tracks.push(layer);trackIndex=project.tracks.length-1;}
 selected=null;changed();
}
function removeNote(){const t=current();if(!t.notes.some(n=>n.id===selected))return;checkpoint();t.notes=t.notes.filter(n=>n.id!==selected);selected=null;changed();}
function midiCtor(){const C=window.Midi||window.TonejsMidi?.Midi;if(!C)throw Error("MIDI library is not loaded. Refresh the page.");return C;}
function midiFile(){
 const C=midiCtor(),m=new C();m.name=project.name;m.header.setTempo(project.bpm);
 const channels=[0,1,2,3,4,5,6,7,8,10,11,12,13,14,15],programs=[...new Set(project.tracks.filter(t=>t.notes.length&&t.program!==128).map(t=>t.program))];
 if(programs.length>channels.length)throw Error("MIDI supports 15 distinct melodic instrument channels plus drums per port. Reduce the number of instruments before exporting.");
 for(const t of project.tracks.filter(t=>t.notes.length)){const tr=m.addTrack();tr.name=t.name;tr.channel=t.program===128?9:channels[programs.indexOf(t.program)];tr.instrument.number=t.program===128?0:t.program;t.notes.forEach(n=>tr.addNote({midi:n.midi,ticks:Math.round(n.beat*m.header.ppq),durationTicks:Math.max(1,Math.round(n.duration*m.header.ppq)),velocity:n.velocity}));}
 return new File([m.toArray()],(project.name.replace(/[^\p{L}\p{N} _.-]/gu,"_")||"sequence")+".mid",{type:"audio/midi"});
}
async function replaceOkay(){return !dirty||await PSMModal.confirm({title:"Replace current project?",message:"Your current draft will be replaced. Save the project first if you want to keep it.",confirmText:"Replace"});}
$("new").onclick=async()=>{if(await replaceOkay())load(blank());};
$("save").onclick=()=>{try{const list=saved();const id=savedId||uid();const item={id,project:clone(project)};const i=list.findIndex(p=>p.id===id);if(i>=0)list[i]=item;else{if(list.length>=Number(panel.dataset.projectLimit))throw Error("Project slots are full. Get another slot in the Studio Shop or delete a saved project.");list.push(item);}localStorage.setItem(prefix+":projects",JSON.stringify(list));savedId=id;dirty=false;refreshSaved();draft();status("Project saved on this browser.");}catch(e){status("Save failed: "+e.message);}};
$("open").onclick=async()=>{const p=saved().find(x=>x.id===$("saved").value);if(!p){status("Choose a saved project.");return;}if(await replaceOkay())try{load(p.project,p.id);}catch(e){status(e.message);}};
$("delete-project").onclick=async()=>{const id=$("saved").value;if(!id)return;if(!await PSMModal.confirm({title:"Delete saved project?",message:"This removes its saved copy from this browser.",danger:true}))return;try{localStorage.setItem(prefix+":projects",JSON.stringify(saved().filter(p=>p.id!==id)));if(savedId===id)savedId=null;refreshSaved();draft();}catch(e){status(e.message);}};
$("import").onchange=async e=>{const file=e.target.files[0];e.target.value="";if(!file||!await replaceOkay())return;try{if(file.size>8*1024*1024)throw Error("MIDI file is too large (8 MB maximum).");const C=midiCtor(),m=new C(await file.arrayBuffer());const ppq=m.header.ppq||480;const tracks=m.tracks.filter(t=>t.notes.length).map(t=>({name:t.name||t.instrument.name,program:t.channel===9?128:t.instrument.number,notes:t.notes.map(n=>({midi:n.midi,beat:n.ticks/ppq,duration:n.durationTicks/ppq,velocity:n.velocity}))}));load({name:file.name.replace(/\.midi?$/i,""),bpm:m.header.tempos?.[0]?.bpm||120,bars:8,tracks:tracks.length?tracks:[blankTrack()]});status("Imported "+allNotes()+" notes across "+project.tracks.length+" tracks · "+project.bpm.toFixed(1)+" BPM. Press Play to listen.");}catch(err){status("Import failed: "+err.message);}};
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
$("program").onchange=e=>chooseInstrument(Number(e.target.value));
$("mute").onchange=e=>{checkpoint();const program=current().program;project.tracks.filter(t=>t.program===program).forEach(t=>t.mute=e.target.checked);changed();};
$("quantize").onclick=()=>{checkpoint();const program=current().program;project.tracks.filter(t=>t.program===program).forEach(t=>t.notes.forEach(n=>n.beat=clamp(snap(n.beat),0,MAX_BEATS-n.duration)));project.bars=Math.max(project.bars,Math.ceil(Math.max(0,...project.tracks.flatMap(t=>t.notes.map(n=>n.beat+n.duration)))/4));changed();};
$("selected").onchange=e=>select(e.target.value||null);
$("add-note").onclick=()=>add(noteFromFields());
$("apply-note").onclick=()=>{const n=current().notes.find(x=>x.id===selected);if(!n)return;checkpoint();Object.assign(n,noteFromFields());project.bars=Math.max(project.bars,Math.ceil((n.beat+n.duration)/4));changed();};
$("delete-note").onclick=removeNote;
$("ruler").onclick=e=>{stop();position=clamp(snap((e.clientX-$("ruler").getBoundingClientRect().left)/zoom),0,project.bars*4);drawPosition();};
$("lanes").addEventListener("pointerdown",e=>{
 if(e.button!==0)return;suppressGridClick=false;const b=e.target.closest(".seq-note");
 if(b){
   const i=Number(b.dataset.track),n=project.tracks[i]?.notes.find(x=>x.id===b.dataset.note);if(!n)return;e.preventDefault();stop();trackIndex=i;selected=n.id;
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
 if(drag||!note)return;
 trackIndex=Number(note.dataset.track);selected=note.dataset.note;removeNote();status("Note deleted. Undo to restore it.");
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
const featuredGroup=document.createElement("optgroup");featuredGroup.label="Popular instruments";featured.forEach(i=>option(featuredGroup,i,instrumentName(i)));$("program").append(featuredGroup);
const families=["Piano","Chromatic percussion","Organ","Guitar","Bass","Strings","Ensemble","Brass","Reed","Pipe","Synth lead","Synth pad","Synth effects","Ethnic","Percussive","Sound effects"];
families.forEach((name,j)=>{const group=document.createElement("optgroup");group.label=name;for(let i=j*8;i<j*8+8;i++)if(!featured.includes(i))option(group,i,instrumentName(i));if(group.children.length)$("program").append(group);});
try{const d=safeJson(prefix+":draft",null);if(d?.project){project=normalize(d.project);savedId=d.savedId||null;dirty=true;}}catch{}
refreshSaved();render();if(!panel.hidden)requestAnimationFrame(scrollPitch);
})();
