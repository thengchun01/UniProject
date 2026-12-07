/* Shared pitch, onset and release judge. All times are song seconds. */
(function(global){
"use strict";
const noteName=m=>["C","C#","D","D#","E","F","F#","G","G#","A","A#","B"][m%12]+(Math.floor(m/12)-1);
class RhythmJudge{
 constructor(notes,fold,onResult,onFeedback){
  this.entries=notes.map(note=>({note,status:"pending",result:null}));
  this.bySource=new Map(this.entries.map(e=>[e.note.source||e.note,e]));
  this.fold=fold;this.onResult=onResult;this.onFeedback=onFeedback;
  this.held=new Map();this.cursor=0;this.settled=0;
 }
 pitch(n){return this.fold?n%12:n;}
 settle(e,result){if(e.status==="done")return;e.status="done";e.result=result;this.settled++;this.onResult(result);}
 missed(e,t){
  this.settle(e,{rhythm:true,expectedMidi:e.note.midi,pressedMidi:null,correct:false,missed:true,timingDeltaMs:250,timeScore:0,holdScore:0,holdCorrect:false,expectedDurationMs:Math.round(e.note.duration*1000),actualDurationMs:0,expectedTimeMs:Math.round(e.note.time*1000),timestamp_ms:Math.max(0,Math.round(t*1000))});
  this.onFeedback("Missed "+noteName(e.note.midi),"miss");
 }
 releaseEntry(e,t,overheld=false){
  const n=e.note,held=Math.max(0,t-e.pressedAt),delta=e.pressedAt-n.time,err=held-n.duration,releaseError=t-n.time-n.duration;
  const releaseTolerance=Math.max(.08,Math.min(.25,n.duration*.2));
  const holdOK=!overheld&&Math.abs(err)<=Math.max(.08,n.duration*.2)&&Math.abs(releaseError)<=releaseTolerance;
  const durationScore=100*Math.max(0,1-Math.max(0,Math.abs(err)-.025)/Math.max(.12,n.duration));
  const releaseScore=100*Math.max(0,1-Math.max(0,Math.abs(releaseError)-.08)/.17);
  const holdScore=overheld?0:Math.round(Math.min(durationScore,releaseScore));
  const timeScore=Math.round(100*Math.max(0,1-Math.max(0,Math.abs(delta)-.06)/.19));
  this.settle(e,{rhythm:true,expectedMidi:n.midi,pressedMidi:e.pressedMidi,correct:true,missed:false,timingDeltaMs:Math.round(delta*1000),timeScore,holdScore,holdCorrect:holdOK,expectedDurationMs:Math.round(n.duration*1000),actualDurationMs:Math.round(held*1000),releaseDeltaMs:Math.round((t-n.time-n.duration)*1000),expectedTimeMs:Math.round(n.time*1000),timestamp_ms:Math.max(0,Math.round(e.pressedAt*1000))});
  this.onFeedback(noteName(n.midi)+" · "+(holdOK?"Good hold":overheld||releaseError>releaseTolerance?"Released late":err>0?"Held too long":"Released early")+" ("+Math.round(held*1000)+" / "+Math.round(n.duration*1000)+" ms; release "+(releaseError>=0?"+":"")+Math.round(releaseError*1000)+" ms)",holdOK?"good":"warn");
 }
 advance(t){
  while(this.cursor<this.entries.length&&this.entries[this.cursor].note.time<t-.25){const e=this.entries[this.cursor++];if(e.status==="pending")this.missed(e,t);}
  for(const group of this.held.values())for(const e of group)if(e.status==="held"&&t>e.note.time+e.note.duration+Math.max(.15,Math.min(.25,e.note.duration*.2)))this.releaseEntry(e,t,true);
 }
 press(key,midi,t){
  if(this.held.has(key))return;this.advance(t);let best=null,distance=Infinity;
  for(let i=this.cursor;i<this.entries.length;i++){const e=this.entries[i],n=e.note;if(n.time>t+.25)break;if(e.status!=="pending"||this.pitch(n.midi)!==this.pitch(midi))continue;const d=Math.abs(n.time-t);if(d<=.25&&d<distance){best=e;distance=d;}}
  if(!best){if(t<-.25)return;this.held.set(key,[]);this.onResult({rhythm:true,extra:true,expectedMidi:midi,pressedMidi:midi,correct:false,missed:false,timeScore:0,holdScore:0,timingDeltaMs:0,timestamp_ms:Math.max(0,Math.round(t*1000))});this.onFeedback("Extra / off-time note · "+noteName(midi),"miss");return;}
  const group=[];
  for(let i=this.cursor;i<this.entries.length;i++){const e=this.entries[i];if(e.note.time>best.note.time+.02)break;if(e.status==="pending"&&this.pitch(e.note.midi)===this.pitch(midi)&&Math.abs(e.note.time-best.note.time)<.02){e.status="held";e.pressedAt=t;e.pressedMidi=midi;group.push(e);}}
  this.held.set(key,group);const delta=t-best.note.time;
  this.onFeedback(noteName(midi)+" · "+(Math.abs(delta)<=.06?"On time":delta<0?"Early":"Late")+" ("+Math.round(Math.abs(delta)*1000)+" ms) · hold the key",Math.abs(delta)<=.06?"good":"warn");
 }
 release(key,t){const group=this.held.get(key);if(!group)return;this.held.delete(key);for(const e of group)if(e.status==="held")this.releaseEntry(e,t);}
 finish(t){for(const e of this.entries){if(e.status==="pending")this.missed(e,t);else if(e.status==="held")this.releaseEntry(e,t,true);}this.held.clear();}
}
global.TastoRhythmJudge=RhythmJudge;
})(typeof window!=="undefined"?window:globalThis);
