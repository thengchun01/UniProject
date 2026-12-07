/* Shared pitch, onset and release judge. All times are song seconds. */
(function(global){
"use strict";
const noteName=m=>["C","C#","D","D#","E","F","F#","G","G#","A","A#","B"][m%12]+(Math.floor(m/12)-1);
const clamp=v=>Math.max(0,Math.min(1,v));
const grades=["poor","good","great","perfect"];
const label=g=>g.charAt(0).toUpperCase()+g.slice(1);
function onsetGrade(delta){const ms=Math.abs(delta)*1000;return ms<=60.00001?"perfect":ms<=120.00001?"great":ms<=250.00001?"good":"poor";}
function holdGrade(score){return score>=95?"perfect":score>=80?"great":score>=55?"good":"poor";}
function lowerGrade(a,b){return grades[Math.min(grades.indexOf(a),grades.indexOf(b))];}
class RhythmJudge{
 constructor(notes,fold,onResult,onFeedback){
  this.entries=notes.slice().sort((a,b)=>a.time-b.time||a.midi-b.midi).map(note=>({note,status:"pending",result:null,grade:null}));
  this.bySource=new Map(this.entries.map(e=>[e.note.source||e.note,e]));
  this.fold=fold;this.onResult=onResult;this.onFeedback=onFeedback;
  this.held=new Map();this.pending=new Set();this.cursor=0;this.settled=0;
 }
 pitch(n){return this.fold?n%12:n;}
 canHit(e,t){return e.status==="pending"&&t>=e.note.time-.25&&t<e.note.time+e.note.duration;}
 settle(e,result){if(e.status==="done")return;e.status="done";e.result=result;e.grade=result.grade;this.pending.delete(e);this.settled++;this.onResult(result);}
 missed(e,t){
  this.settle(e,{rhythm:true,grade:"miss",expectedMidi:e.note.midi,pressedMidi:null,correct:false,missed:true,timingDeltaMs:Math.round((t-e.note.time)*1000),timeScore:0,holdScore:0,holdCorrect:false,expectedDurationMs:Math.round(e.note.duration*1000),actualDurationMs:0,expectedTimeMs:Math.round(e.note.time*1000),timestamp_ms:Math.max(0,Math.round(t*1000))});
  this.onFeedback("Missed "+noteName(e.note.midi),"miss","miss");
 }
 releaseEntry(e,t,overheld=false){
  const n=e.note,end=n.time+n.duration,held=Math.max(0,t-e.pressedAt),delta=e.pressedAt-n.time;
  const coverage=clamp((Math.min(t,end)-Math.max(e.pressedAt,n.time))/Math.max(.001,n.duration));
  const releaseError=t-end,releaseTolerance=Math.max(.08,Math.min(.25,n.duration*.2));
  const releaseOK=!overheld&&Math.abs(releaseError)<=releaseTolerance;
  const durationScore=100*clamp(coverage+Math.min(.025/n.duration,.05));
  const releaseScore=100*clamp(1-Math.max(0,Math.abs(releaseError)-.08)/.17);
  const holdScore=overheld?0:Math.round(Math.min(durationScore,releaseScore));
  const holdOK=releaseOK&&coverage>=.8;
  const onset=e.onsetGrade;
  const timeScore=onset==="perfect"?100:onset==="great"?85:onset==="good"?65:Math.round(10+30*clamp((end-e.pressedAt)/n.duration));
  const grade=lowerGrade(onset,holdGrade(holdScore));
  this.settle(e,{rhythm:true,grade,onsetGrade:onset,expectedMidi:n.midi,pressedMidi:e.pressedMidi,correct:true,missed:false,timingDeltaMs:Math.round(delta*1000),timeScore,holdScore,holdCorrect:holdOK,expectedDurationMs:Math.round(n.duration*1000),actualDurationMs:Math.round(held*1000),releaseDeltaMs:Math.round(releaseError*1000),holdCoverage:Math.round(coverage*100),expectedTimeMs:Math.round(n.time*1000),timestamp_ms:Math.max(0,Math.round(e.pressedAt*1000))});
  const detail=overheld||releaseError>releaseTolerance?"Released late":releaseError< -releaseTolerance?"Released early":coverage<.8?"Released on time · partial hold":"Good hold";
  this.onFeedback(noteName(n.midi)+" · "+detail+" ("+Math.round(coverage*100)+"% held; release "+(releaseError>=0?"+":"")+Math.round(releaseError*1000)+" ms)",grade,grade);
 }
 advance(t){
  // Start looking for a note 250 ms before its onset. Long notes remain
  // recoverable until their own end, even if shorter later notes expire first.
  while(this.cursor<this.entries.length&&this.entries[this.cursor].note.time<=t+.25){
   const e=this.entries[this.cursor++];if(e.status==="pending")this.pending.add(e);
  }
  for(const e of this.pending)if(t>=e.note.time+e.note.duration)this.missed(e,t);
  for(const group of this.held.values())for(const e of group)if(e.status==="held"&&t>e.note.time+e.note.duration+Math.max(.15,Math.min(.25,e.note.duration*.2)))this.releaseEntry(e,t,true);
 }
 press(key,midi,t,allowed=null){
  if(this.held.has(key))return;this.advance(t);
  let best=null,distance=Infinity;
  for(const e of this.pending){
   if((allowed&&!allowed.has(e))||!this.canHit(e,t)||this.pitch(e.note.midi)!==this.pitch(midi))continue;
   const d=Math.abs(e.note.time-t);if(d<distance){best=e;distance=d;}
  }
  if(!best){if(allowed){this.onFeedback("Try the highlighted note or chord","warn");return;}if(t<-.25)return;this.held.set(key,[]);this.onResult({rhythm:true,grade:"extra",extra:true,expectedMidi:midi,pressedMidi:midi,correct:false,missed:false,timeScore:0,holdScore:0,timingDeltaMs:0,timestamp_ms:Math.max(0,Math.round(t*1000))});this.onFeedback("Extra / off-time note · "+noteName(midi),"miss","extra");return;}
  const group=[];
  for(const e of this.pending){
   if((!allowed||allowed.has(e))&&this.canHit(e,t)&&this.pitch(e.note.midi)===this.pitch(midi)&&(allowed||Math.abs(e.note.time-best.note.time)<.02)){
    e.status="held";e.pressedAt=t;e.pressedMidi=midi;e.onsetGrade=onsetGrade(t-e.note.time);e.grade=e.onsetGrade;group.push(e);this.pending.delete(e);
   }
  }
  this.held.set(key,group);const delta=t-best.note.time,grade=best.grade;
  this.onFeedback(noteName(midi)+" · "+(Math.abs(delta)<=.06?"On time":delta<0?"Early":"Late")+" ("+Math.round(Math.abs(delta)*1000)+" ms) · hold until the note ends",grade,grade);
 }
 release(key,t){const group=this.held.get(key);if(!group)return;this.held.delete(key);for(const e of group)if(e.status==="held")this.releaseEntry(e,t);}
 finish(t){for(const e of this.entries){if(e.status==="pending")this.missed(e,t);else if(e.status==="held")this.releaseEntry(e,t,true);}this.held.clear();this.pending.clear();}
}
// A practice-only musical clock. Time spent waiting is discarded rather
// than caught up later. Chords within 20 ms share one gate.
class WaitForInputClock{
 constructor(entries,start,now){
  this.groups=[];this.index=0;this.position=start;this.lastWall=now;
  for(const e of entries){
   let group=this.groups[this.groups.length-1];
   if(!group||e.note.time-group.time>=.02){group={time:e.note.time,entries:new Set()};this.groups.push(group);}
   group.entries.add(e);
  }
 }
 currentGroup(){
  while(this.index<this.groups.length){
   const g=this.groups[this.index];
   if([...g.entries].some(e=>e.status==="pending"))return g;
   this.index++;
  }
  return null;
 }
 time(now){
  const elapsed=Math.max(0,now-this.lastWall)/1000;
  this.lastWall=Math.max(now,this.lastWall);
  const group=this.currentGroup(),next=this.position+elapsed;
  this.position=group?Math.max(this.position,Math.min(next,group.time)):next;
  return this.position;
 }
 waiting(){
  const g=this.currentGroup();
  return !!g&&this.position>=g.time-1e-7;
 }
 required(){
  return [...(this.currentGroup()?.entries||[])].filter(e=>e.status==="pending");
 }
}
// Select consecutive onset groups; keep the full durations of the chosen
// notes, even when an earlier sustained note extends beyond the last chord.
function snapPracticeRange(notes,a,b,duration){
 const clampTime=t=>Math.max(0,Math.min(duration,Number(t)||0));
 a=clampTime(a);b=clampTime(b);if(b<a)[a,b]=[b,a];
 const groups=[];
 for(const n of notes.filter(n=>Number.isFinite(n.time)&&Number.isFinite(n.duration)&&n.duration>0&&n.time>=0&&n.time<duration).slice().sort((a,b)=>a.time-b.time)){
  let g=groups[groups.length-1];
  if(!g||n.time-g.start>=.02){g={start:n.time,last:n.time,end:Math.min(duration,n.time+n.duration)};groups.push(g);}
  g.last=n.time;g.end=Math.max(g.end,Math.min(duration,n.time+n.duration));
 }
 if(!groups.length)return null;
 const nearest=(items,value,field)=>items.reduce((best,g)=>Math.abs(g[field]-value)<Math.abs(best[field]-value)?g:best);
 const first=nearest(groups,a,"start"),i=groups.indexOf(first);
 const candidates=groups.slice(i);
 const last=b>=duration-1e-7?candidates[candidates.length-1]:nearest(candidates,b,"end");
 const selected=groups.slice(i,groups.indexOf(last)+1);
 return {start:first.start,end:Math.max(...selected.map(g=>g.end)),lastOnset:last.last};
}
global.TastoSnapPracticeRange=snapPracticeRange;
global.TastoRhythmJudge=RhythmJudge;
global.TastoWaitForInputClock=WaitForInputClock;
})(typeof window!=="undefined"?window:globalThis);
