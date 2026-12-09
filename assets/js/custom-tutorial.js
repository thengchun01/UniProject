(function(){
    'use strict';
    const initial=document.getElementById('ct-initial');
    if(!initial)return;
    let initialBlocks;
    try{initialBlocks=JSON.parse(initial.textContent);}catch(e){initialBlocks=[];}
    const types={text:'Text',sheet:'Music sheet',piano:'Piano',image:'Image'};
    const imageInputs=new WeakMap(),imagePreviews=new WeakMap();
    const durations={w:4,h:2,q:1,'8':.5,'16':.25};
    const base={C:0,D:2,E:4,F:5,G:7,A:9,B:11};
    const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
    const icon=name=>{
        const ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg'),use=document.createElementNS(ns,'use');
        svg.setAttribute('class','psm-icon');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');svg.setAttribute('focusable','false');use.setAttribute('href','#psm-icon-'+name);svg.append(use);return svg;
    };
    function actionLabel(b,label,name,end=false){
        b.replaceChildren();
        if(name&&!end)b.append(icon(name));
        if(label)b.append(document.createTextNode(label));
        if(name&&end)b.append(icon(name));
    }
    const button=(label,fn,cls='ct-btn')=>{
        const b=el('button',cls);b.type='button';b.addEventListener('click',fn);
        const actions={'← Keys':['Keys','chevron-left'],'Keys →':['Keys','chevron-right',true],'Restart exercise':['Restart exercise','restart'],'Close piano':['Close piano','close'],'← Previous part':['Previous part','arrow-left'],'Next part →':['Next part','arrow-right',true],'← Move section':['Move section','arrow-left'],'Move section →':['Move section','arrow-right',true],'↑':['','arrow-up'],'↓':['','arrow-down'],'Remove':['Remove','trash'],'Delete section':['Delete section','trash'],'Clear image':['Clear image','close']};
        const spec=actions[label];
        if(spec)actionLabel(b,...spec);else b.textContent=label;
        if(label==='← Keys'||label==='Keys →')b.setAttribute('aria-label',label==='← Keys'?'Scroll keys left':'Scroll keys right');
        return b;
    };
    const core=()=>window.PianoCore;
    function parseNotes(raw,sheet){
        const parts=String(raw||'').trim().split(/[\s,]+/).filter(Boolean);
        if(parts.length>64)throw Error('Use at most 64 notes.');
        return parts.map(part=>{
            let m;
            if(sheet&&(m=/^R(?:\/(w|h|q|8|16))?$/i.exec(part)))return {rest:true,duration:(m[1]||'q').toLowerCase()};
            m=(sheet?/^([A-G])(#|b)?([0-8])(?:\/(w|h|q|8|16))?$/i:/^([A-G])(#|b)?([0-8])$/i).exec(part);
            if(!m)throw Error('Invalid note: '+part);
            const name=m[1].toUpperCase()+(m[2]||'').toLowerCase()+m[3];
            const midi=12*(Number(m[3])+1)+base[m[1].toUpperCase()]+(m[2]==='#'?1:(m[2]?.toLowerCase()==='b'?-1:0));
            if(midi<21||midi>108)throw Error('Use notes within A0–C8.');
            return {midi,name,duration:(m[4]||'q').toLowerCase()};
        });
    }
    function renderScore(host,notes,clef){
        host.replaceChildren();
        if(!notes.length){host.append(el('p','ct-muted','No notes added yet.'));return;}
        const VF=window.VexFlow||window.Vex?.Flow;
        if(!VF?.Renderer){host.append(el('p','ct-muted','Notation renderer unavailable.'));return;}
        // Keep pitch spelling and octave exact, unlike the simplified built-in tutorial staff.
        const measures=[];let current=[],beats=0;
        notes.forEach(n=>{
            const duration=durations[n.duration]||1;
            if(current.length&&beats+duration>4){measures.push(current);current=[];beats=0;}
            current.push(n);beats+=duration;
            if(beats>=4){measures.push(current);current=[];beats=0;}
        });
        if(current.length)measures.push(current);
        for(let i=0;i<measures.length;i+=3){
            const line=measures.slice(i,i+3);
            const paper=el('div','ct-score-line');host.append(paper);
            const widths=line.map(m=>Math.max(200,m.length*42+90));
            const renderer=new VF.Renderer(paper,VF.Renderer.Backends.SVG);
            renderer.resize(widths.reduce((a,b)=>a+b,0)+20,170);
            const ctx=renderer.getContext();
            let x=10;
            line.forEach((measure,index)=>{
                const width=widths[index];
                const stave=new VF.Stave(x,42,width);
                if(index===0)stave.addClef(clef).addTimeSignature('4/4');
                stave.setContext(ctx).draw();
                const accidentals=new Map();
                const tickables=measure.map(n=>{
                    const match=/^([A-G])(#|b)?([0-8])$/.exec(n.name||'');
                    const accidental=match?.[2]||'';
                    const key=n.rest?(clef==='bass'?'d/3':'b/4'):(match[1].toLowerCase()+accidental+'/'+match[3]);
                    const note=new VF.StaveNote({clef,keys:[key],duration:n.duration+(n.rest?'r':'')});
                    if(!n.rest){
                        const pitchKey=match[1]+match[3],previous=accidentals.get(pitchKey)||'';
                        if(accidental||previous!==accidental)note.addModifier(new VF.Accidental(accidental||'n'),0);
                        accidentals.set(pitchKey,accidental);
                    }
                    return note;
                });
                const voice=new VF.Voice({num_beats:4,beat_value:4}).setStrict(false);
                voice.addTickables(tickables);
                new VF.Formatter().joinVoices([voice]).format([voice],width-(index===0?100:40));
                voice.draw(ctx,stave);x+=width;
            });
        }
    }
    function scoreData(block){
        if(Array.isArray(block.roll))return {roll:block.roll,bars:block.bars};
        return window.TutorialScore.fromLegacy(parseNotes(block.notation,block.type==='sheet'));
    }
    // Old Piano blocks become Music Sheet blocks without changing the effective
    // student mode, retaining the original notes even if composition was off.
    function normalizeMusic(block){
        if(block.type!=='piano')return block;
        const guided=typeof block.guided_practice==='boolean'?block.guided_practice:typeof block.enable_sequencer==='boolean'?block.enable_sequencer:!Array.isArray(block.roll)&&!!String(block.notation||'').trim();
        const composition=typeof block.composition_enabled==='boolean'?block.composition_enabled:guided||block.show_sheet===true;
        const data=scoreData(block);
        return {type:'sheet',title:block.title||'Piano',roll:data.roll,bars:data.bars,
            show_sheet:composition&&block.show_sheet===true,enable_piano:true,guided_practice:composition&&guided,
            clef:block.clef==='bass'?'bass':'treble',hint:block.hint!==false,labels:block.labels!==false,octave:block.octave||4};
    }
    function sheetVisible(block){return block.type==='sheet'&&block.show_sheet!==false;}
    function guidedEnabled(block){return block.type==='sheet'&&block.enable_piano===true&&block.guided_practice!==false;}
    function practiceGroups(block){
        if(guidedEnabled(block)){
            const data=scoreData(block);
            return window.TutorialScore.practiceSteps(data.roll,data.bars);
        }
        return [];
    }
    function linkedScore(host,block){
        try{const data=scoreData(block);return window.TutorialScore.render(host,data.roll,data.bars,block.clef==='bass'?'bass':'treble')||(()=>{});}
        catch(e){host.replaceChildren(el('p','ct-score-error','Unable to render: '+e.message));return ()=>{};}
    }
    // A new step must receive fresh key presses; held pitches from a previous
    // step cannot satisfy the next chord. Every chord pitch must remain held.
    function matchesStep(group,fresh,held){
        if(!group?.length)return false;
        const pitches=group.map(n=>n.midi);
        return pitches.every(m=>fresh.has(m)&&held.has(m))&&(group.length===1||held.size===pitches.length);
    }
    let active=null;
    function deactivate(){
        if(!active)return;
        active.host.replaceChildren();
        active.open.hidden=false;
        active=null;
    }
    async function sound(midi){
        try{
            if(!core())return;
            const synth=await core().initAudio();
            if(synth&&window.Tone)synth.triggerAttackRelease(core().midiName(midi),.3,Tone.now(),.72);
        }catch(e){}
    }
    function updateExercise(a){
        a.host.querySelectorAll('.train-hint').forEach(key=>key.classList.remove('train-hint'));
        const target=a.notes[a.step];
        if(target&&a.block.hint!==false){
            const keys=target.map(n=>a.keyboard.querySelector('.key[data-midi="'+n.midi+'"]')).filter(Boolean);
            for(const key of keys)key.classList.add('train-hint');
            if(keys.length){
                const kb=a.keyboard,key=keys[0];
                const x=key.getBoundingClientRect().left-kb.getBoundingClientRect().left+kb.scrollLeft;
                if(x<kb.scrollLeft||x+key.offsetWidth>kb.scrollLeft+kb.clientWidth)kb.scrollLeft=Math.max(0,x-kb.clientWidth/2);
            }
        }
        if(!target&&a.notes.length){
            a.feedback.textContent='Exercise completed · '+a.notes.length+'/'+a.notes.length;
            a.feedback.dataset.state='success';
        }else if(a.notes.length){
            const prompt=target.length>1?'Hold these notes together':'Play the next note';
            a.feedback.textContent=a.step+' / '+a.notes.length+' · '+(a.block.hint!==false?'Play '+target.map(n=>n.name).join(' + '):prompt)+(target.length>1?' (together)':'');
            a.feedback.dataset.state='';
        }else a.feedback.textContent='Free play · Choose any key.';
    }
    function heldPitches(a){return new Set([...a.held].map(k=>Number(k.split(':').pop())));}
    function restartExercise(a,mistake=false){
        a.step=0;
        a.fresh.clear();
        // Retain physical held-key state. All keys must be released before
        // a fresh attempt, especially after an incomplete or incorrect chord.
        a.waitForRelease=a.held.size>0;
        a.onReset();
        updateExercise(a);
        if(mistake||a.waitForRelease){
            a.feedback.textContent=(mistake?'Wrong note · Exercise restarted. ':'Exercise restarted. ')+(a.waitForRelease?'Release all keys to begin again.':'Start from the first note.');
            a.feedback.dataset.state=mistake?'error':'';
        }
    }
    function press(a,midi,source){
        if(active!==a||!Number.isInteger(midi)||midi<a.start||midi>a.end)return;
        const token=source+':'+midi;
        if(a.held.has(token))return;
        const alreadyHeld=heldPitches(a).has(midi);
        a.held.add(token);
        if(alreadyHeld)return;
        a.keyboard.querySelector('.key[data-midi="'+midi+'"]')?.classList.add('active-key');
        sound(midi);
        const target=a.notes[a.step];
        if(!target||a.waitForRelease)return;
        if(!target.some(n=>n.midi===midi)){
            restartExercise(a,true);return;
        }
        a.fresh.add(midi);
        if(matchesStep(target,a.fresh,heldPitches(a))){
            a.step++;a.fresh.clear();a.onStep(a.step);updateExercise(a);
            if(a.step===a.notes.length)a.onDone();
        }else if(target.length>1){
            a.feedback.textContent='Keep the correct keys held and complete the chord.';
            a.feedback.dataset.state='';
        }
    }
    function release(a,midi,source){
        if(active!==a)return;
        a.held.delete(source+':'+midi);
        if(!heldPitches(a).has(midi)){
            a.fresh.delete(midi);
            a.keyboard.querySelector('.key[data-midi="'+midi+'"]')?.classList.remove('active-key');
        }
        if(a.waitForRelease&&a.held.size===0){
            a.waitForRelease=false;
            updateExercise(a);
        }
    }
    function mountPiano(host,open,block,notes,progress,onStep,onDone,onReset){
        deactivate();
        if(!core()){host.append(el('p','ct-muted','Piano engine unavailable. Refresh and try again.'));return;}
        open.hidden=true;
        const octave=Math.min(7,Math.max(1,Number(block.octave)||4));
        // Always allow all 88 pitches, even for guided exercises.
        const start=21,end=108;
        const feedback=el('p','ct-feedback');feedback.setAttribute('role','status');
        const keyboard=el('div','ct-keyboard');keyboard.tabIndex=0;keyboard.setAttribute('aria-label','Interactive piano. Focus here to play with your keyboard.');
        const controls=el('div','ct-actions');
        const a={host,open,block,notes,step:progress,keyboard,feedback,start,end,onStep,onDone,onReset,waitForRelease:false,held:new Set(),fresh:new Set(),physical:new Map()};
        controls.append(button('← Keys',()=>{keyboard.scrollLeft-=Math.max(80,keyboard.clientWidth*.65);}),button('Keys →',()=>{keyboard.scrollLeft+=Math.max(80,keyboard.clientWidth*.65);}));
        if(notes.length)controls.append(button('Restart exercise',()=>restartExercise(a)));
        controls.append(button('Close piano',()=>{deactivate();open.focus();}));
        host.append(feedback,keyboard,controls);
        active=a;
        core().syncKeySizing({root:keyboard});
        core().createPianoKeys(keyboard,{start,end,centered:true,showLabels:block.labels!==false,enableKeyboard:false,enableMidi:false,
            onDown:(midi,source)=>press(a,midi,source),onUp:(midi,source)=>release(a,midi,source)});
        keyboard.addEventListener('keydown',event=>{
            if(event.ctrlKey||event.metaKey||event.altKey||event.repeat||event.key==='Tab')return;
            const key=event.key.toLowerCase(),midi=core().getKeybindMap('double')[key];
            if(!Number.isInteger(midi)||midi<start||midi>end)return;
            event.preventDefault();a.physical.set(key,midi);press(a,midi,'keyboard');
        });
        keyboard.addEventListener('keyup',event=>{
            const key=event.key.toLowerCase(),midi=a.physical.get(key);
            if(midi!==undefined){a.physical.delete(key);release(a,midi,'keyboard');}
        });
        keyboard.addEventListener('blur',()=>{
            for(const midi of a.physical.values())release(a,midi,'keyboard');
            a.physical.clear();
        });
        const initialKey=keyboard.querySelector('.key[data-midi="'+(notes[progress]?.[0]?.midi??(octave+1)*12)+'"]');
        if(initialKey)keyboard.scrollLeft=Math.max(0,initialKey.getBoundingClientRect().left-keyboard.getBoundingClientRect().left+keyboard.scrollLeft-keyboard.clientWidth/3);
        keyboard.focus({preventScroll:true});updateExercise(a);
    }
    window.addEventListener('globalMidiMessage',event=>{
        if(!active)return;
        const {type,note,velocity}=event.detail||{};
        if(type==='noteon'&&velocity!==0)press(active,Number(note),'midi');
        else if(type==='noteoff'||type==='noteon')release(active,Number(note),'midi');
    });
    function imageSource(block){
        const local=imagePreviews.get(block);if(local)return local;
        const id=Number(block.image_id);
        const api=window.PSM_CONFIG?.apiBase;
        return Number.isInteger(id)&&id>0&&api?api+'/custom_tutorial_image.php?id='+encodeURIComponent(id):'';
    }
    function showImage(host,block){
        host.replaceChildren();const src=imageSource(block);
        if(!src){host.append(el('p','ct-muted','No image selected.'));return;}
        const figure=el('figure','ct-image-figure ct-image-'+(['small','medium','full'].includes(block.width)?block.width:'full'));
        const img=el('img','ct-lesson-image');img.src=src;img.alt=String(block.alt||'');img.loading='lazy';img.decoding='async';
        img.addEventListener('error',()=>{img.replaceWith(el('p','ct-muted','Image unavailable.'));});
        figure.append(img);if(block.caption)figure.append(el('figcaption','',block.caption));host.append(figure);
    }
    // The earliest unfinished required exercise is the only progression gate.
    function firstCheckpoint(required,done){
        return [...required].sort((a,b)=>a-b).find(index=>!done.has(index))??Infinity;
    }
    function normalizeSections(data){
        if(!Array.isArray(data))return [];
        return data.filter(x=>x&&typeof x==='object').map(entry=>{
            const grouped=entry.type==='section'&&Array.isArray(entry.widgets);
            return {type:'section',title:String(entry.title||''),widgets:(grouped?entry.widgets:[entry]).filter(b=>b&&Object.hasOwn(types,b.type)).map(normalizeMusic)};
        });
    }
    function renderLesson(host,data,onProgress,review=false){
        deactivate();host.replaceChildren();
        // Keep the actual editor widget objects for unsaved image previews.
        const parts=normalizeSections(data),done=new Set(),sections=new Map(),passedExercises=new Set(),required=new Map();
        const allParts=new Set(parts.map((_,i)=>i));let current=0;
        const progress=host.id==='ct-viewer-content'?document.getElementById('ct-part-progress'):null;
        const outline=document.getElementById(host.id==='ct-preview-content'?'ct-preview-outline':'ct-outline');
        if(outline)outline.replaceChildren();
        parts.forEach((part,index)=>{
            const keys=new Set();
            part.widgets.forEach((block,i)=>{
                if(guidedEnabled(block)){
                    const key=index+':'+i;
                    // Invalid or empty required exercises fail closed in the preview.
                    keys.add(key);
                    if(review)passedExercises.add(key);
                }
            });
            required.set(index,keys);
        });
        if(review)allParts.forEach(index=>done.add(index));
        function canFinish(index){return [...(required.get(index)||[])].every(key=>passedExercises.has(key));}
        function status(){
            const gate=firstCheckpoint(allParts,done);
            for(const [index,section] of sections){
                const locked=index>gate,passed=done.has(index),selected=index===current;
                section.card.hidden=!selected;
                section.content.inert=locked;
                if(section.outline){
                    section.outline.disabled=locked;
                    section.outline.classList.toggle('active',selected);
                    if(selected)section.outline.setAttribute('aria-current','step');else section.outline.removeAttribute('aria-current');
                    section.outlineStatus.classList.toggle('completed',passed);
                    section.outlineStatus.replaceChildren(passed?icon('check'):locked?icon('lock'):document.createTextNode(String(index+1)));
                    section.outline.setAttribute('aria-label','Part '+(index+1)+': '+section.title+(locked?' · Locked':passed?' · Completed':''));
                }
                for(const [key,state] of section.states){
                    const completed=passedExercises.has(key);
                    state.textContent=completed?'Exercise completed':'Required exercise · Finish to continue';
                    state.dataset.state=completed?'success':'required';
                }
                if(section.summary){
                    const keys=required.get(index);
                    section.summary.textContent=[...keys].filter(k=>passedExercises.has(k)).length+' / '+keys.size+' required exercises completed';
                }
                section.next.disabled=!canFinish(index);
                actionLabel(section.next,index===parts.length-1?(passed?'Part completed':'Finish part'):'Next part',index===parts.length-1?(passed?'check':null):'arrow-right',true);
                section.next.hidden=index===parts.length-1&&passed;
            }
            if(progress)progress.textContent=done.size+' / '+parts.length+' parts completed';
            onProgress?.(done.size,parts.length,current);
        }
        function go(index,focus=true){
            if(!sections.has(index)||index>firstCheckpoint(allParts,done))return;
            deactivate();current=index;status();
            if(focus){const heading=sections.get(index).heading;heading.scrollIntoView({block:'start'});heading.tabIndex=-1;heading.focus({preventScroll:true});}
        }
        parts.forEach((part,index)=>{
            const card=el('section','ct-lesson-widget ct-active-part');card.id='ct-lesson-block-'+index;card.hidden=index!==0;
            const heading=el('div','ct-widget-heading'),title=part.title||'Part '+(index+1);
            heading.append(el('span','ct-widget-type','Part '+(index+1)+' of '+parts.length),el('h2','',title));
            const sectionContent=el('div','ct-section-content');
            const section={card,heading,content:sectionContent,title,outline:null,states:new Map(),summary:null,next:null};
            sections.set(index,section);card.append(heading,sectionContent);
            if(outline){
                const nav=button('',()=>go(index),'ct-outline-step');
                section.outlineStatus=el('span','section-status',String(index+1));section.outlineStatus.setAttribute('aria-hidden','true');
                const name=el('span','ct-part-label');name.append(el('strong','','Part '+(index+1)),el('small','',title));
                nav.append(section.outlineStatus,name);section.outline=nav;outline.append(nav);
            }
            part.widgets.forEach((block,widgetIndex)=>{
                const type=types[block.type];if(!type)return;
                const exerciseKey=index+':'+widgetIndex;
                const content=el('div','ct-section-widget');
                if(block.title&&block.title!==title)content.append(el('h3','ct-section-widget-title',block.title));
                if(required.get(index).has(exerciseKey)){
                    const state=el('p','ct-checkpoint-state');state.setAttribute('role','status');section.states.set(exerciseKey,state);content.append(state);
                }
                sectionContent.append(content);
            if(block.type==='text')content.append(el('p','ct-text-content',block.text||''));
            else if(block.type==='sheet'){
                const notation=sheetVisible(block),piano=block.enable_piano===true;
                let markScore=()=>{};
                if(notation){
                    const paper=el('div','ct-score-paper'+(piano?' ct-linked-score':''));
                    if(piano&&guidedEnabled(block))markScore=linkedScore(paper,block);
                    else{
                        try{if(Array.isArray(block.roll))window.TutorialScore.render(paper,block.roll,block.bars,block.clef==='bass'?'bass':'treble');else renderScore(paper,parseNotes(block.notation,true),block.clef==='bass'?'bass':'treble');}
                        catch(error){paper.replaceChildren(el('p','ct-score-error','Unable to render: '+error.message));}
                    }
                    content.append(paper);
                    if(!piano&&!Array.isArray(block.roll))content.append(el('p','ct-notation',block.notation||''));
                }
                if(piano){
                    let notes=[];
                    try{notes=practiceGroups(block);}
                    catch(error){content.append(el('p','ct-muted',error.message));return;}
                    let step=0;
                    const description=el('p','ct-muted',notes.length?(notation?'Follow the sheet and play the highlighted note or chord. Rests are skipped.':'Play each note in sequence.')+' '+notes.length+' step(s).':(notation?'Read the sheet and play freely. No required notes.':'Explore the virtual piano freely.'));
                    const playHost=el('div','ct-practice-host');
                    if(!notation&&notes.length)content.append(el('p','ct-muted','Guided practice · Follow the target keys and feedback.'));
                    const open=button(notes.length?'Start practice':'Open piano',()=>{
                        if(notes.length)markScore(step,true);
                        mountPiano(playHost,open,block,notes,step,n=>{step=n;markScore(step,true);},()=>{passedExercises.add(exerciseKey);open.textContent='Review piano';status();},()=>{step=0;markScore(0,true);open.textContent=passedExercises.has(exerciseKey)?'Review piano':'Start practice';status();});
                    },'ct-btn ct-primary');
                    content.append(description);
                    if(notes.some(group=>group.length>1))content.append(el('p','ct-muted','For chords, hold the keys together using your computer keyboard, a MIDI device or multi-touch. Release keys between steps.'));
                    content.append(open,playHost);
                }
            }else if(block.type==='image'){
                const media=el('div','ct-image-view');showImage(media,block);content.append(media);
            }

            });
            if(!part.widgets.length)sectionContent.append(el('p','ct-muted','This section has no widgets yet.'));
            if(required.get(index).size){
                section.summary=el('p','ct-section-exercise-summary');section.summary.setAttribute('role','status');sectionContent.append(section.summary);
            }
            const navigation=el('div','lesson-nav ct-part-nav');
            const previous=button('← Previous part',()=>go(index-1));previous.disabled=index===0;
            section.next=button('Next part →',()=>{
                if(!canFinish(index))return;
                done.add(index);
                if(index+1<parts.length)go(index+1);else status();
            },'ct-btn ct-primary');
            navigation.append(previous,section.next);sectionContent.append(navigation);host.append(card);
        });
        if(!parts.length)host.append(el('div','ct-empty','No sections added yet.'));
        status();
    }
    const form=document.getElementById('ct-form');
    if(form){
        const list=document.getElementById('ct-widget-list'),empty=document.getElementById('ct-editor-empty');
        const preview=document.getElementById('ct-preview-area'),previewButton=document.getElementById('ct-preview');
        const target=document.getElementById('ct-blocks-input');
        const addButtons=[...document.querySelectorAll('[data-add-widget]')];
        const defaults={text:{title:'',text:''},sheet:{title:'',notation:'',clef:'treble',show_sheet:true,enable_piano:false,guided_practice:true,hint:true,labels:true,octave:4},image:{title:'',image_id:0,alt:'',caption:'',width:'full'}};
        const parts=normalizeSections(initialBlocks).map(part=>({...part,widgets:part.widgets.map(b=>({...defaults[b.type],...b}))}));
        if(!parts.length)parts.push({type:'section',title:'',widgets:[]});
        let selectedPart=0,blocks=parts[0].widgets,dirty=false,previewing=false;
        const allWidgets=()=>parts.flatMap(p=>p.widgets);
        const switchPart=index=>{selectedPart=index;blocks=parts[index].widgets;renderEditor();};
        const mark=()=>{dirty=true;};
        function field(block,key,label,kind,options){
            const wrap=el('label','ct-field');wrap.append(el('span','',label));
            const input=el(kind==='textarea'?'textarea':kind==='select'?'select':'input','');
            if(kind==='select'){options.forEach(([v,t])=>{const o=el('option','',t);o.value=v;input.append(o);});}
            else if(kind==='textarea')input.rows=key==='text'?5:3;
            else input.type='text';
            if(key==='title')input.maxLength=100;
            if(key==='alt')input.maxLength=200;
            if(key==='caption')input.maxLength=500;
            if(key==='text')input.maxLength=5000;
            if(key==='notation')input.maxLength=block.type==='sheet'?900:500;
            input.value=String(block[key]??'');
            input.addEventListener('input',()=>{block[key]=key==='octave'?Number(input.value):input.value;mark();});
            wrap.append(input);return [wrap,input];
        }
        function check(block,key,label){
            const wrap=el('label','ct-check'),input=el('input','');input.type='checkbox';input.checked=block[key]===true;
            input.addEventListener('change',()=>{block[key]=input.checked;mark();});
            wrap.append(input,el('span','',label));return wrap;
        }
        function releaseImage(block){
            const src=imagePreviews.get(block);if(src)URL.revokeObjectURL(src);
            imagePreviews.delete(block);imageInputs.delete(block);
        }
        function renderImageEditor(card,block){
            const media=el('div','ct-image-preview');
            let input=imageInputs.get(block);
            if(!input){
                input=el('input','ct-image-file');input.type='file';input.accept='image/jpeg,image/png,image/webp';input.setAttribute('aria-label','Upload image');
                imageInputs.set(block,input);
            }
            const update=()=>showImage(media,block);
            input.onchange=()=>{
                const file=input.files[0];
                if(file&&(file.size>2*1024*1024||!['image/jpeg','image/png','image/webp',''].includes(file.type))){
                    alert('Choose a JPEG, PNG or WebP image of at most 2 MB.');input.value='';
                }
                const prior=imagePreviews.get(block);if(prior)URL.revokeObjectURL(prior);
                imagePreviews.delete(block);
                if(input.files[0])imagePreviews.set(block,URL.createObjectURL(input.files[0]));
                mark();update();
            };
            const fileField=el('label','ct-field');fileField.append(el('span','','Upload or replace image'),input);
            const [alt,altInput]=field(block,'alt','Image description (alt text)','text');
            const [caption,captionInput]=field(block,'caption','Caption (optional)','textarea');
            const [width,widthInput]=field(block,'width','Image size','select',[['small','Small'],['medium','Medium'],['full','Full width']]);
            [altInput,captionInput,widthInput].forEach(x=>x.addEventListener('input',update));
            card.append(media,fileField,el('p','ct-muted','JPEG, PNG or WebP · 2 MB per image · Saved when you save or publish the tutorial.'),alt,caption,width,
                button('Clear image',()=>{input.value='';const prior=imagePreviews.get(block);if(prior)URL.revokeObjectURL(prior);imagePreviews.delete(block);block.image_id=0;mark();update();},'ct-btn ct-danger'));
            update();
        }
        const editorOutline=document.getElementById('ct-editor-outline'),sectionSettings=document.getElementById('ct-section-settings'),addSection=document.getElementById('ct-add-section');
        function renderPartIndex(){
            if(!editorOutline)return;
            editorOutline.replaceChildren();sectionSettings.replaceChildren();
            parts.forEach((part,index)=>{
                const tab=button('',()=>switchPart(index),'ct-section-tab');
                tab.setAttribute('role','tab');tab.id='ct-section-tab-'+index;tab.setAttribute('aria-controls','ct-widget-list');tab.setAttribute('aria-selected',String(index===selectedPart));
                tab.tabIndex=index===selectedPart?0:-1;
                tab.append(el('strong','','Part '+(index+1)),el('small','ct-tab-title',part.title||'Untitled section'),el('span','ct-tab-count',part.widgets.length+' widgets'));
                tab.addEventListener('keydown',event=>{
                    const to=event.key==='ArrowRight'?(index+1)%parts.length:event.key==='ArrowLeft'?(index+parts.length-1)%parts.length:event.key==='Home'?0:event.key==='End'?parts.length-1:-1;
                    if(to>=0){event.preventDefault();switchPart(to);editorOutline.children[to]?.focus();}
                });
                editorOutline.append(tab);
            });
            list.setAttribute('role','tabpanel');list.setAttribute('aria-labelledby','ct-section-tab-'+selectedPart);
            const part=parts[selectedPart],title=field(part,'title','Section title','text');
            title[1].placeholder='e.g. Introduction and practice';
            title[1].addEventListener('input',()=>{const name=editorOutline.children[selectedPart]?.querySelector('.ct-tab-title');if(name)name.textContent=part.title||'Untitled section';});
            const actions=el('div','ct-actions');
            const move=delta=>{
                const to=selectedPart+delta;if(to<0||to>=parts.length)return;
                [parts[selectedPart],parts[to]]=[parts[to],parts[selectedPart]];mark();switchPart(to);
            };
            const left=button('← Move section',()=>move(-1)),right=button('Move section →',()=>move(1));
            left.disabled=selectedPart===0;right.disabled=selectedPart===parts.length-1;
            const remove=button('Delete section',()=>{
                if(!confirm('Delete this section and all '+part.widgets.length+' widgets?'))return;
                part.widgets.forEach(releaseImage);parts.splice(selectedPart,1);
                if(!parts.length)parts.push({type:'section',title:'',widgets:[]});
                mark();switchPart(Math.min(selectedPart,parts.length-1));
            },'ct-btn ct-danger');
            actions.append(left,right,remove);sectionSettings.append(title[0],actions);
            addSection.disabled=parts.length>=40;
        }
        addSection.addEventListener('click',()=>{
            if(parts.length>=40)return;
            parts.push({type:'section',title:'',widgets:[]});mark();switchPart(parts.length-1);
            sectionSettings.querySelector('input')?.focus();
        });
        function renderEditor(focusIndex){
            deactivate();list.replaceChildren();renderPartIndex();
            blocks.forEach((block,index)=>{
                const card=el('section','ct-widget-editor');card.dataset.index=index;
                const bar=el('div','ct-widget-toolbar');
                bar.append(el('strong','','Widget '+(index+1)+' · '+types[block.type]));
                const actions=el('div','ct-actions');
                const up=button('↑',()=>{[blocks[index-1],blocks[index]]=[blocks[index],blocks[index-1]];mark();renderEditor(index-1);});
                const down=button('↓',()=>{[blocks[index+1],blocks[index]]=[blocks[index],blocks[index+1]];mark();renderEditor(index+1);});
                up.disabled=index===0;down.disabled=index===blocks.length-1;up.setAttribute('aria-label','Move widget up');down.setAttribute('aria-label','Move widget down');
                actions.append(up,down,button('Remove',()=>{if(!confirm('Remove this widget?'))return;releaseImage(block);blocks.splice(index,1);mark();renderEditor(Math.min(index,blocks.length-1));},'ct-btn ct-danger'));
                                if(parts.length>1){
                    const destination=el('select','ct-widget-destination');destination.setAttribute('aria-label','Move widget to section');
                    parts.forEach((part,i)=>{if(i===selectedPart)return;const option=el('option','','Part '+(i+1)+(part.title?' · '+part.title:''));option.value=i;destination.append(option);});
                    const move=button('Move to',()=>{const to=Number(destination.value);if(!parts[to]||to===selectedPart)return;blocks.splice(index,1);parts[to].widgets.push(block);mark();switchPart(to);});
                    const moveRow=el('div','ct-widget-move');moveRow.append(destination,move);card.append(bar,moveRow);
                }else card.append(bar);
                card.append(field(block,'title','Widget title (optional)','text')[0]);
                if(block.type==='text')card.append(field(block,'text','Lesson text','textarea')[0]);
                else if(block.type==='image')renderImageEditor(card,block);
                else if(block.type==='sheet'){
                    const composition=el('div','ct-composition-panel');
                    const head=el('div','ct-composition-heading');
                    head.append(el('strong','','Sequencer editor'),el('p','ct-muted','Compose notes and chords once, then choose how the student uses them.'));
                    const roll=el('div','ct-roll-editor');
                    const options=el('div','ct-composition-options');
                    const notation=check(block,'show_sheet','Show music sheet');
                    const piano=check(block,'enable_piano','Enable piano');
                    const sheetSettings=el('div','ct-composition-option-details');
                    const [clef,clefInput]=field(block,'clef','Clef','select',[['treble','Treble'],['bass','Bass']]);
                    sheetSettings.append(clef);
                    const pianoSettings=el('div','ct-composition-option-details ct-music-piano-settings');
                    const guided=check(block,'guided_practice','Require guided practice');
                    const guideSettings=el('div','ct-piano-guide-settings');
                    guideSettings.append(check(block,'hint','Highlight target keys'),el('p','ct-muted','Correct notes and chords unlock the next tutorial section. A wrong note restarts this exercise.'));
                    const tryHost=el('div','ct-practice-host');
                    const tryButton=button('Try free piano',()=>mountPiano(tryHost,tryButton,block,[],0,()=>{},()=>{},()=>{}));
                    pianoSettings.append(field(block,'octave','Starting view','select',Array.from({length:7},(_,i)=>[i+1,'C'+(i+1)]))[0],check(block,'labels','Show key labels'),guided,guideSettings,tryButton,tryHost);
                    const mode=el('p','ct-composition-mode');mode.setAttribute('role','status');
                    options.append(el('strong','','Student experience'),notation,sheetSettings,piano,pianoSettings,mode);
                    composition.append(head,roll,options);
                    card.append(composition);
                    let refresh=null;
                    try{
                        const legacy=Array.isArray(block.roll)?[]:parseNotes(block.notation,true);
                        refresh=window.TutorialScore.mount(roll,block,legacy,mark);
                    }catch(e){roll.append(el('p','ct-muted','Cannot load sequencer: '+e.message));}
                    function update(){
                        sheetSettings.hidden=!sheetVisible(block);
                        pianoSettings.hidden=!block.enable_piano;
                        guideSettings.hidden=!guidedEnabled(block);
                        if(!block.enable_piano&&active?.host===tryHost)deactivate();
                        mode.textContent='Student mode: '+(guidedEnabled(block)?'Required guided practice':block.enable_piano?'Free play':sheetVisible(block)?'Read-only notation':'No visible content')+(sheetVisible(block)&&block.enable_piano?' with music sheet':'');
                        refresh?.();
                    }
                    notation.addEventListener('change',update);piano.addEventListener('change',update);guided.addEventListener('change',update);
                    clefInput.addEventListener('input',()=>refresh?.());update();
                }
                list.append(card);
            });
            empty.hidden=blocks.length>0;
            addButtons.forEach(b=>b.disabled=allWidgets().length>=40||previewing||(b.dataset.addWidget==='image'&&(form.dataset.imagesReady!=='1'||allWidgets().filter(x=>x.type==='image').length>=6)));
            if(Number.isInteger(focusIndex)&&focusIndex>=0)list.children[focusIndex]?.querySelector('input,textarea')?.focus();
        }
        addButtons.forEach(b=>b.addEventListener('click',()=>{
            const type=b.dataset.addWidget;
            if(allWidgets().length>=40||!Object.hasOwn(defaults,type)||(type==='image'&&(form.dataset.imagesReady!=='1'||allWidgets().filter(x=>x.type==='image').length>=6)))return;
            blocks.push(type==='sheet'?{type,...defaults[type],roll:[],bars:2}:{type,...defaults[type]});mark();renderEditor(blocks.length-1);
        }));
        previewButton.addEventListener('click',()=>{
            previewing=!previewing;previewButton.textContent=previewing?'Return to editor':'Preview';previewButton.setAttribute('aria-pressed',String(previewing));
            list.hidden=previewing;empty.hidden=previewing||blocks.length>0;preview.hidden=!previewing;
            if(editorOutline)editorOutline.parentElement.hidden=previewing;
            addButtons.forEach(b=>b.disabled=previewing||allWidgets().length>=40||(b.dataset.addWidget==='image'&&(form.dataset.imagesReady!=='1'||allWidgets().filter(x=>x.type==='image').length>=6)));
            if(previewing)renderLesson(document.getElementById('ct-preview-content'),parts);
            else deactivate();
        });
        form.addEventListener('input',mark);
        form.addEventListener('submit',event=>{
            const publish=event.submitter?.value==='publish';
            try{
                if(publish&&parts.some(p=>!p.widgets.length))throw Error('Add at least one widget to every section before publishing.');
                let uploadBytes=0;
                allWidgets().forEach((b,i)=>{
                    if(publish&&b.type==='text'&&!String(b.text||'').trim())throw Error('Enter text in widget '+(i+1)+'.');
                    if(b.type==='sheet'){
                        const data=scoreData(b);
                        window.TutorialScore.validate(data.roll,data.bars);
                        if(publish&&!sheetVisible(b)&&!b.enable_piano)throw Error('Show notation or enable piano in widget '+(i+1)+'.');
                        const hasNotation=Array.isArray(b.roll)?b.roll.length>0:parseNotes(b.notation,true).length>0;
                        if(publish&&sheetVisible(b)&&!hasNotation)throw Error('Add notes or turn off notation in widget '+(i+1)+'.');
                        if(publish&&guidedEnabled(b)&&!data.roll.length)throw Error('Add playable notes in widget '+(i+1)+' before requiring guided practice.');
                    }
                    if(b.type==='image'){
                        const input=imageInputs.get(b),file=input?.files[0];
                        // Uploads are appended in flattened section order by formdata.
                        if(file)uploadBytes+=file.size;
                        if(publish&&!file&&!b.image_id)throw Error('Upload an image for widget '+(i+1)+'.');
                        if(publish&&!String(b.alt||'').trim())throw Error('Enter an image description for widget '+(i+1)+'.');
                    }
                });
                if(uploadBytes>6*1024*1024)throw Error('Upload at most 6 MB of new images per save. Save a draft first, then add the remaining images.');
                if(event.submitter?.value==='draft'&&event.submitter.textContent.includes('Unpublish')&&!confirm('Unpublish this tutorial? Students will no longer have access.')){event.preventDefault();return;}
                if(publish&&dirty&&form.dataset.published==='1'&&!confirm('Publish these changes? Students will need to complete the revised lesson again.')){event.preventDefault();return;}
                target.value=JSON.stringify(parts.map(p=>({type:'section',title:p.title,widgets:p.widgets.map(({notes,...rest})=>rest)})));
                dirty=false;
            }catch(error){event.preventDefault();alert(error.message);}
        });
        form.addEventListener('formdata',event=>{
            allWidgets().forEach((b,i)=>{const file=imageInputs.get(b)?.files[0];if(b.type==='image'&&file)event.formData.append('ct_image_'+i,file,file.name);});
        });
        window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
        renderEditor();
    }
    const viewer=document.getElementById('ct-viewer-content');
    if(viewer){
        const complete=document.getElementById('ct-complete-btn'),hint=document.getElementById('ct-completion-hint');
        const completion=document.getElementById('ct-completion');
        renderLesson(viewer,Array.isArray(initialBlocks)?initialBlocks:[],(n,total,current)=>{
            const finished=total>0&&n===total;
            if(completion)completion.hidden=!finished||current!==total-1;
            if(complete){complete.disabled=!finished;if(hint)hint.textContent='All '+total+' parts completed. Save your tutorial completion.';}
        },viewer.dataset.completed==='1');
    }
})();
