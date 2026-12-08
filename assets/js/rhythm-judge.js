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
  this.chords=[];this.stagedKeys=new Map();
  for(const e of this.entries){
   let chord=this.chords[this.chords.length-1];
   if(!chord||e.note.time-chord.time>=.02){
    chord={time:e.note.time,entries:[],attempts:new Map(),required:new Set(),end:Infinity};this.chords.push(chord);
   }
   chord.entries.push(e);chord.required.add(this.pitch(e.note.midi));
   chord.end=Math.min(chord.end,e.note.time+e.note.duration);e.chord=chord;
  }
 }
 pitch(n){return this.fold?n%12:n;}
 canHit(e,t){return e.status==="pending"&&t>=e.note.time-.25&&t<e.note.time+e.note.duration;}
 settle(e,result){if(e.status==="done")return;e.status="done";e.result=result;e.grade=result.grade;this.pending.delete(e);this.settled++;this.onResult(result,e.note);}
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
  for(const e of this.pending){
   const chord=e.chord;
   if(chord.required.size>1&&t>=chord.end){
    // A chord can only be recovered while all of its notes can still overlap.
    this.clearChordAttempt(chord);
    for(const member of chord.entries)if(member.status==="pending")this.missed(member,t);
   }else if(t>=e.note.time+e.note.duration)this.missed(e,t);
  }
  for(const group of this.held.values())for(const e of group)if(e.status==="held"&&t>e.note.time+e.note.duration+Math.max(.15,Math.min(.25,e.note.duration*.2)))this.releaseEntry(e,t,true);
 }
 clearChordAttempt(chord){
  for(const attempt of chord.attempts.values())this.stagedKeys.delete(attempt.key);
  chord.attempts.clear();
 }
 commitPress(key,midi,t,entries){
  for(const e of entries){
   e.status="held";e.pressedAt=t;e.pressedMidi=midi;e.onsetGrade=onsetGrade(t-e.note.time);e.grade=e.onsetGrade;this.pending.delete(e);
  }
  this.held.set(key,entries);
 }
 stageChord(best,key,midi,t,allowed){
  const chord=best.chord,pitch=this.pitch(midi);
  if(chord.attempts.has(pitch))return false;
  chord.attempts.set(pitch,{key,midi,t});this.stagedKeys.set(key,{chord,pitch});
  if(chord.attempts.size<chord.required.size){
   this.onFeedback("Hold the chord together · "+chord.attempts.size+" / "+chord.required.size+" keys","warn");
   return false;
  }
  const attempts=[...chord.attempts.values()];
  const spread=Math.max(...attempts.map(a=>a.t))-Math.min(...attempts.map(a=>a.t));
  // In Step-by-step the musical clock pauses; all required pitches must
  // overlap physically, but assembling the chord slowly is allowed.
  // In real-time modes additionally limit the onset spread to 120 ms.
  if(!allowed&&spread>.1200001){
   this.clearChordAttempt(chord);
   this.onFeedback("Chord too spread out · release and press the notes together","warn");
   return false;
  }
  if(chord.entries.some(e=>!this.canHit(e,t)||(allowed&&!allowed.has(e)))){
   this.clearChordAttempt(chord);return false;
  }
  for(const attempt of attempts){
   const entries=chord.entries.filter(e=>this.pitch(e.note.midi)===this.pitch(attempt.midi));
   this.commitPress(attempt.key,attempt.midi,attempt.t,entries);
  }
  this.clearChordAttempt(chord);
  const grade=chord.entries.reduce((g,e)=>lowerGrade(g,e.onsetGrade),"perfect");
  this.onFeedback("Chord accepted · hold until each note ends",grade,grade);
  return true;
 }
 press(key,midi,t,allowed=null){
  if(this.held.has(key)||this.stagedKeys.has(key))return false;this.advance(t);
  let best=null,distance=Infinity;
  for(const e of this.pending){
   if((allowed&&!allowed.has(e))||!this.canHit(e,t)||this.pitch(e.note.midi)!==this.pitch(midi))continue;
   const d=Math.abs(e.note.time-t);if(d<distance){best=e;distance=d;}
  }
  if(!best){if(allowed){this.onFeedback("Try the highlighted note or chord","warn");return false;}if(t<-.25)return false;this.held.set(key,[]);this.onResult({rhythm:true,grade:"extra",extra:true,expectedMidi:midi,pressedMidi:midi,correct:false,missed:false,timeScore:0,holdScore:0,timingDeltaMs:0,timestamp_ms:Math.max(0,Math.round(t*1000))});this.onFeedback("Extra / off-time note · "+noteName(midi),"miss","extra");return false;}
  if(best.chord.required.size>1)return this.stageChord(best,key,midi,t,allowed);
  const group=best.chord.entries.filter(e=>(!allowed||allowed.has(e))&&this.canHit(e,t)&&this.pitch(e.note.midi)===this.pitch(midi));
  this.commitPress(key,midi,t,group);
  const delta=t-best.note.time,grade=best.grade;
  this.onFeedback(noteName(midi)+" · "+(Math.abs(delta)<=.06?"On time":delta<0?"Early":"Late")+" ("+Math.round(Math.abs(delta)*1000)+" ms) · hold until the note ends",grade,grade);
  return true;
 }
 release(key,t){
  const staged=this.stagedKeys.get(key);
  if(staged){
   staged.chord.attempts.delete(staged.pitch);this.stagedKeys.delete(key);
   this.onFeedback("Play the chord together · keep the required keys held","warn");
   return;
  }
  const group=this.held.get(key);if(!group)return;this.held.delete(key);for(const e of group)if(e.status==="held")this.releaseEntry(e,t);
 }
 finish(t){for(const e of this.entries){if(e.status==="pending")this.missed(e,t);else if(e.status==="held")this.releaseEntry(e,t,true);}this.held.clear();this.pending.clear();for(const chord of this.chords)this.clearChordAttempt(chord);}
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
const GRADE_POINTS=Object.freeze({perfect:100,great:80,good:60,poor:30,miss:0});
function gradeOf(e){
 if(e.extra)return "extra";
 if(e.missed||e.correct===false)return "miss";
 return Object.prototype.hasOwnProperty.call(GRADE_POINTS,e.grade)?e.grade:null;
}
// Letter ranks use the same rounded, normalized score stored in History.
const RANKS=[[95,"A+"],[90,"A"],[85,"A-"],[80,"B+"],[75,"B"],[70,"B-"],[65,"C+"],[60,"C"],[55,"C-"],[50,"D+"],[45,"D"],[40,"D-"],[0,"F"]];
function rankForScore(score){
 if(score===null||score===undefined||!Number.isFinite(Number(score)))return "—";
 const n=Math.max(0,Math.min(100,Math.round(Number(score))));
 return RANKS.find(([min])=>n>=min)[1];
}
// Judge streaks in musical order, rather than the order long notes happen
// to be released or missed notes expire. Extra notes use their press time.
function comboSummary(events){
 const ordered=events.map((e,index)=>({e,index,time:(!e.extra&&Number.isFinite(e.expectedTimeMs)?e.expectedTimeMs:Number.isFinite(e.timestamp_ms)?e.timestamp_ms:Number.isFinite(e.eventTimeMs)?e.eventTimeMs:index)}))
  .sort((a,b)=>a.time-b.time||a.index-b.index);
 let combo=0,max=0;
 for(const {e} of ordered){
  const grade=gradeOf(e);
  combo=["perfect","great","good"].includes(grade)?combo+1:0;
  max=Math.max(max,combo);
 }
 return {combo,max_combo:max};
}
function gradeSummary(events,expectedCount){
 const counts={perfect:0,great:0,good:0,poor:0,miss:0,extra:0,unknown:0};
 let earned=0,consumed=0,hasGrades=false;
 for(const e of events){
  if(e.rhythm===true&&typeof e.grade==="string")hasGrades=true;
  const g=gradeOf(e);
  if(g==="extra"){counts.extra++;continue;}
  consumed++;
  if(!g){counts.unknown++;continue;}
  counts[g]++;earned+=GRADE_POINTS[g];
 }
 const expected=Math.max(consumed,Math.floor(Number(expectedCount)||0)),maximum=expected*100,penalty=counts.extra*20,raw=Math.max(0,earned-penalty);
 const score=maximum?Math.round(raw/maximum*100):0;
 return {scoring_version:"grades-v1",grade_counts:counts,raw_score:raw,max_score:maximum,earned_points:earned,extra_penalty:penalty,score,rank:rankForScore(score),...comboSummary(events),consumed,expected,available:counts.unknown===0,hasGrades};
}
global.TastoRankForScore=rankForScore;
global.TastoComboSummary=comboSummary;
global.TastoGradePoints=GRADE_POINTS;
global.TastoGradeOf=gradeOf;
global.TastoGradeSummary=gradeSummary;
global.TastoSnapPracticeRange=snapPracticeRange;
global.TastoRhythmJudge=RhythmJudge;
global.TastoWaitForInputClock=WaitForInputClock;
})(typeof window!=="undefined"?window:globalThis);
