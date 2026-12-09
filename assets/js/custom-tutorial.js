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
    const button=(label,fn,cls='ct-btn')=>{const b=el('button',cls,label);b.type='button';b.addEventListener('click',fn);return b;};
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
    function guidedPreference(block){
        return typeof block.guided_practice==='boolean'?block.guided_practice:typeof block.enable_sequencer==='boolean'?block.enable_sequencer:!Array.isArray(block.roll)&&!!String(block.notation||'').trim();
    }
    function compositionEnabled(block){
        return block.type==='piano'&&(typeof block.composition_enabled==='boolean'?block.composition_enabled:guidedPreference(block)||block.show_sheet===true);
    }
    function guidedEnabled(block){return compositionEnabled(block)&&guidedPreference(block);}
    function pianoSheetEnabled(block){return compositionEnabled(block)&&block.show_sheet===true;}
    function practiceGroups(block){
        if((block.type==='sheet'&&block.enable_piano===true)||guidedEnabled(block)){
            const data=scoreData(block);
            return window.TutorialScore.practiceSteps(data.roll,data.bars);
        }
        return [];
    }
    function normalizePiano(block){
        const guided=guidedPreference(block),composition=compositionEnabled(block);
        if(!Array.isArray(block.roll)){
            const data=scoreData(block);
            block.roll=data.roll;block.bars=Math.max(2,data.bars);
        }
        block.composition_enabled=composition;block.guided_practice=guided;
        delete block.enable_sequencer;
        delete block.notation;delete block.notes;
        return block;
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
        if(!target)return;
        if(!target.some(n=>n.midi===midi)){
            a.feedback.textContent='Not quite · Release incorrect keys and try again.';
            a.feedback.dataset.state='error';return;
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
        const a={host,open,block,notes,step:progress,keyboard,feedback,start,end,onStep,onDone,held:new Set(),fresh:new Set(),physical:new Map()};
        controls.append(button('← Keys',()=>{keyboard.scrollLeft-=Math.max(80,keyboard.clientWidth*.65);}),button('Keys →',()=>{keyboard.scrollLeft+=Math.max(80,keyboard.clientWidth*.65);}));
        if(notes.length)controls.append(button('Restart exercise',()=>{a.step=0;a.fresh.clear();onReset();updateExercise(a);}));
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
    function renderLesson(host,blocks,onProgress,review=false){
        deactivate();host.replaceChildren();
        const required=new Set(),done=new Set(),sections=new Map();
        const outline=document.getElementById('ct-outline');
        if(outline)outline.replaceChildren();
        blocks.forEach((block,index)=>{
            if(block.type==='piano'||(block.type==='sheet'&&block.enable_piano===true)){
                try{if(practiceGroups(block).length)required.add(index);}catch(e){required.add(index);}
            }
        });
        if(review)required.forEach(index=>done.add(index));
        function status(){
            const gate=firstCheckpoint(required,done);
            for(const [index,section] of sections){
                const locked=index>gate,passed=required.has(index)&&done.has(index);
                section.content.hidden=locked;
                section.content.inert=locked;
                section.lock.hidden=!locked;
                section.card.classList.toggle('ct-section-locked',locked);
                section.card.classList.toggle('ct-section-passed',passed);
                if(section.outline){
                    section.outline.disabled=locked;
                    section.outline.textContent=String(index+1)+'. '+section.title+(locked?' · Locked':passed?' · Completed':index===gate?' · Required':'');
                }
                if(section.state) {
                    section.state.textContent=passed?'Checkpoint completed':'Required checkpoint · Finish to continue';
                    section.state.dataset.state=passed?'success':'required';
                }
                if(section.next)section.next.hidden=!passed||index===blocks.length-1;
            }
            onProgress?.(done.size,required.size);
        }
        blocks.forEach((block,index)=>{
            const type=types[block.type];if(!type)return;
            const card=el('section','ct-lesson-widget');card.id='ct-lesson-block-'+index;
            const heading=el('div','ct-widget-heading');
            heading.append(el('span','ct-widget-type',String(index+1).padStart(2,'0')+' · '+type),el('h2','',block.title||type));
            card.append(heading);
            const content=el('div','ct-section-content'),lock=el('p','ct-section-lock','Complete the earlier required piano exercise to unlock this section.');
            lock.hidden=true;
            const section={card,content,lock,title:block.title||type,outline:null,state:null,next:null};
            sections.set(index,section);
            if(outline){
                const nav=button(String(index+1)+'. '+section.title,()=>{card.scrollIntoView({block:'start'});heading.tabIndex=-1;heading.focus({preventScroll:true});},'ct-outline-step');
                section.outline=nav;outline.append(nav);
            }
            if(required.has(index)){
                section.state=el('p','ct-checkpoint-state');section.state.setAttribute('role','status');
                content.append(section.state);
            }
            card.append(lock,content);
            if(block.type==='text')content.append(el('p','ct-text-content',block.text||''));
            else if(block.type==='sheet'||block.type==='piano'){
                const sheet=block.type==='sheet',linked=sheet?block.enable_piano===true:pianoSheetEnabled(block);
                let markScore=()=>{};
                if(sheet||linked){
                    const paper=el('div','ct-score-paper'+(linked?' ct-linked-score':''));
                    if(linked)markScore=linkedScore(paper,block);
                    else{
                        try{if(Array.isArray(block.roll))window.TutorialScore.render(paper,block.roll,block.bars,block.clef==='bass'?'bass':'treble');else renderScore(paper,parseNotes(block.notation,true),block.clef==='bass'?'bass':'treble');}
                        catch(error){paper.replaceChildren(el('p','ct-score-error','Unable to render: '+error.message));}
                    }
                    content.append(paper);
                    if(sheet&&!linked&&!Array.isArray(block.roll))content.append(el('p','ct-notation',block.notation||''));
                }
                if(!sheet||linked){
                    let notes=[];
                    try{notes=practiceGroups(block);}
                    catch(error){content.append(el('p','ct-muted',error.message));host.append(card);return;}
                    let step=0;
                    const description=el('p','ct-muted',notes.length?(linked?'Follow the sheet and play the highlighted note or chord. Rests are skipped.':'Play each note in sequence.')+' '+notes.length+' step(s).':(linked?'Read the sheet and play freely. No required notes.':'Explore the virtual piano freely.'));
                    const playHost=el('div','ct-practice-host');
                    if(!linked&&notes.length)content.append(el('p','ct-muted','Guided practice · Follow the target keys and feedback.'));
                    const open=button(notes.length?'Start practice':'Open piano',()=>{
                        if(notes.length)markScore(step,true);
                        mountPiano(playHost,open,block,notes,step,n=>{step=n;markScore(step,true);},()=>{done.add(index);open.textContent='Review piano';status();},()=>{step=0;markScore(0,true);open.textContent=done.has(index)?'Review piano':'Start practice';status();});
                    },'ct-btn ct-primary');
                    content.append(description);
                    if(notes.some(group=>group.length>1))content.append(el('p','ct-muted','For chords, hold the keys together using your computer keyboard, a MIDI device or multi-touch. Release keys between steps.'));
                    content.append(open,playHost);
                }
            }else if(block.type==='image'){
                const media=el('div','ct-image-view');showImage(media,block);content.append(media);
            }
            if(required.has(index)){
                section.next=button('Continue to next section →',()=>{
                    const next=sections.get(index+1);
                    if(!next||next.content.hidden)return;
                    deactivate();next.card.scrollIntoView({block:'start'});next.card.tabIndex=-1;next.card.focus({preventScroll:true});
                },'ct-btn ct-primary ct-next-section');
                section.next.hidden=true;
                content.append(section.next);
            }
            host.append(card);
        });
        if(!blocks.length)host.append(el('div','ct-empty','No widgets added yet.'));
        status();
    }
    const form=document.getElementById('ct-form');
    if(form){
        const list=document.getElementById('ct-widget-list'),empty=document.getElementById('ct-editor-empty');
        const preview=document.getElementById('ct-preview-area'),previewButton=document.getElementById('ct-preview');
        const target=document.getElementById('ct-blocks-input');
        const addButtons=[...document.querySelectorAll('[data-add-widget]')];
        const defaults={text:{title:'',text:''},sheet:{title:'',notation:'',clef:'treble',enable_piano:false,hint:true,labels:true},image:{title:'',image_id:0,alt:'',caption:'',width:'full'},piano:{title:'',hint:true,labels:true,octave:4,show_sheet:false,clef:'treble'}};
        let blocks=Array.isArray(initialBlocks)?initialBlocks.filter(b=>b&&Object.hasOwn(types,b.type)).map(b=>{const block={...defaults[b.type],...b};return block.type==='piano'?normalizePiano(block):block;}):[],dirty=false,previewing=false;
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
        function linkToggle(block,key,enable,disable,panel,update){
            const toggle=button('',()=>{
                block[key]=block[key]!==true;mark();sync();update?.();
            });
            toggle.classList.add('ct-link-toggle');
            function sync(){
                const enabled=block[key]===true;
                toggle.textContent=enabled?disable:enable;
                toggle.setAttribute('aria-pressed',String(enabled));
                panel.hidden=!enabled;
            }
            sync();return toggle;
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
        function renderEditor(focusIndex){
            deactivate();list.replaceChildren();
            blocks.forEach((block,index)=>{
                const card=el('section','ct-widget-editor');card.dataset.index=index;
                const bar=el('div','ct-widget-toolbar');
                bar.append(el('strong','',String(index+1).padStart(2,'0')+' · '+types[block.type]));
                const actions=el('div','ct-actions');
                const up=button('↑',()=>{[blocks[index-1],blocks[index]]=[blocks[index],blocks[index-1]];mark();renderEditor(index-1);});
                const down=button('↓',()=>{[blocks[index+1],blocks[index]]=[blocks[index],blocks[index+1]];mark();renderEditor(index+1);});
                up.disabled=index===0;down.disabled=index===blocks.length-1;up.setAttribute('aria-label','Move widget up');down.setAttribute('aria-label','Move widget down');
                actions.append(up,down,button('Remove',()=>{if(!confirm('Remove this widget?'))return;releaseImage(block);blocks.splice(index,1);mark();renderEditor(Math.min(index,blocks.length-1));},'ct-btn ct-danger'));
                bar.append(actions);card.append(bar,field(block,'title','Widget title (optional)','text')[0]);
                if(block.type==='text')card.append(field(block,'text','Lesson text','textarea')[0]);
                else if(block.type==='image')renderImageEditor(card,block);
                else if(block.type==='sheet'){
                    const [clef,clefInput]=field(block,'clef','Clef','select',[['treble','Treble'],['bass','Bass']]);
                    const roll=el('div','ct-roll-editor');card.append(clef,roll);
                    try{
                        const legacy=Array.isArray(block.roll)?[]:parseNotes(block.notation,true);
                        const refresh=window.TutorialScore.mount(roll,block,legacy,mark);
                        clefInput.addEventListener('input',refresh);
                    }catch(e){roll.append(el('p','ct-muted','Cannot load score: '+e.message));}
                    const panel=el('div','ct-linked-settings');
                    panel.append(el('p','ct-muted','Students practise the notes and chords from this sheet before unlocking the next section. No duplicate sequence is needed.'),check(block,'hint','Highlight target keys'),check(block,'labels','Show key labels'));
                    card.append(linkToggle(block,'enable_piano','＋ Enable piano','✓ Piano enabled · Disable',panel),panel);
                }else if(block.type==='piano'){
                    const settings=el('div','ct-piano-settings');
                    settings.append(field(block,'octave','Starting view','select',Array.from({length:7},(_,i)=>[i+1,'C'+(i+1)]))[0],check(block,'labels','Show key labels'));
                    card.append(el('p','ct-muted','Free play by default. All 88 keys are available; the starting view only changes where the keyboard opens.'),settings);
                    const composition=el('div','ct-composition-panel');
                    const head=el('div','ct-composition-heading');
                    head.append(el('strong','','Sequencer editor'),el('p','ct-muted','Draw the notes and chords once. Choose how students will use them below.'));
                    const roll=el('div','ct-roll-editor ct-piano-roll');
                    const options=el('div','ct-composition-options');
                    const notation=check(block,'show_sheet','Show music sheet');
                    const guided=check(block,'guided_practice','Enable guided practice');
                    const sheetSettings=el('div','ct-composition-option-details');
                    const [clef,clefInput]=field(block,'clef','Clef','select',[['treble','Treble'],['bass','Bass']]);
                    sheetSettings.append(clef,el('p','ct-muted','Show the same composition as traditional notation.'));
                    const guideSettings=el('div','ct-composition-option-details');
                    guideSettings.append(check(block,'hint','Highlight target keys'),el('p','ct-muted','Students must play the correct notes and chords before the next tutorial section unlocks.'));
                    const mode=el('p','ct-composition-mode');mode.setAttribute('role','status');
                    options.append(el('strong','','Student experience'),notation,sheetSettings,guided,guideSettings,mode);
                    composition.append(head,roll,options);
                    let refresh=null;
                    function update(){
                        const enabled=compositionEnabled(block);
                        sheetSettings.hidden=!block.show_sheet;
                        guideSettings.hidden=!block.guided_practice;
                        mode.textContent='Student mode: '+(guidedEnabled(block)?'Guided practice':'Free play')+(pianoSheetEnabled(block)?' with music sheet':'');
                        if(enabled&&!refresh){
                            try{refresh=window.TutorialScore.mount(roll,block,[],mark);}
                            catch(e){roll.replaceChildren(el('p','ct-muted','Cannot load sequencer: '+e.message));}
                        }else if(enabled)refresh?.();
                    }
                    const toggle=linkToggle(block,'composition_enabled','＋ Add composition','✓ Composition enabled · Disable',composition,update);
                    const tryHost=el('div','ct-practice-host');
                    const tryButton=button('Try free piano',()=>mountPiano(tryHost,tryButton,block,[],0,()=>{},()=>{},()=>{}));
                    card.append(tryButton,tryHost,toggle,composition);
                    notation.addEventListener('change',update);
                    guided.addEventListener('change',update);
                    clefInput.addEventListener('input',()=>refresh?.());update();
                }
                list.append(card);
            });
            empty.hidden=blocks.length>0;
            addButtons.forEach(b=>b.disabled=blocks.length>=40||previewing||(b.dataset.addWidget==='image'&&(form.dataset.imagesReady!=='1'||blocks.filter(x=>x.type==='image').length>=6)));
            if(Number.isInteger(focusIndex)&&focusIndex>=0)list.children[focusIndex]?.querySelector('input,textarea')?.focus();
        }
        addButtons.forEach(b=>b.addEventListener('click',()=>{
            const type=b.dataset.addWidget;
            if(blocks.length>=40||!Object.hasOwn(types,type)||(type==='image'&&(form.dataset.imagesReady!=='1'||blocks.filter(x=>x.type==='image').length>=6)))return;
            blocks.push(type==='sheet'?{type,...defaults[type],roll:[],bars:2}:type==='piano'?{type,...defaults[type],roll:[],bars:2,composition_enabled:false,guided_practice:false}:{type,...defaults[type]});mark();renderEditor(blocks.length-1);
        }));
        previewButton.addEventListener('click',()=>{
            previewing=!previewing;previewButton.textContent=previewing?'Return to editor':'Preview';previewButton.setAttribute('aria-pressed',String(previewing));
            list.hidden=previewing;empty.hidden=previewing||blocks.length>0;preview.hidden=!previewing;
            addButtons.forEach(b=>b.disabled=previewing||blocks.length>=40||(b.dataset.addWidget==='image'&&(form.dataset.imagesReady!=='1'||blocks.filter(x=>x.type==='image').length>=6)));
            if(previewing)renderLesson(document.getElementById('ct-preview-content'),blocks);
            else deactivate();
        });
        form.addEventListener('input',mark);
        form.addEventListener('submit',event=>{
            const publish=event.submitter?.value==='publish';
            try{
                if(publish&&!blocks.length)throw Error('Add at least one widget before publishing.');
                let uploadBytes=0;
                blocks.forEach((b,i)=>{
                    if(publish&&b.type==='text'&&!String(b.text||'').trim())throw Error('Enter text in widget '+(i+1)+'.');
                    if(b.type==='sheet'){
                        if(Array.isArray(b.roll)){window.TutorialScore.validate(b.roll,b.bars);if(publish&&!b.roll.length)throw Error('Add music notes in widget '+(i+1)+'.');}
                        else{if(publish&&!String(b.notation||'').trim())throw Error('Add music notes in widget '+(i+1)+'.');parseNotes(b.notation,true);}
                    }
                    if(b.type==='piano'){
                        const data=scoreData(b);
                        window.TutorialScore.validate(data.roll,data.bars);
                        if(publish&&(guidedEnabled(b)||pianoSheetEnabled(b))&&!data.roll.length)throw Error('Add notes in piano widget '+(i+1)+' using the sequencer, or turn off guided practice and music sheet.');
                    }
                    if(publish&&b.type==='sheet'&&b.enable_piano===true&&!practiceGroups(b).length)throw Error('Add playable notes in widget '+(i+1)+' before enabling linked practice.');
                    if(b.type==='image'){
                        const input=imageInputs.get(b),file=input?.files[0];
                        if(input)input.name='ct_image_'+i;
                        if(file)uploadBytes+=file.size;
                        if(publish&&!file&&!b.image_id)throw Error('Upload an image for widget '+(i+1)+'.');
                        if(publish&&!String(b.alt||'').trim())throw Error('Enter an image description for widget '+(i+1)+'.');
                    }
                });
                if(uploadBytes>6*1024*1024)throw Error('Upload at most 6 MB of new images per save. Save a draft first, then add the remaining images.');
                if(event.submitter?.value==='draft'&&event.submitter.textContent.includes('Unpublish')&&!confirm('Unpublish this tutorial? Students will no longer have access.')){event.preventDefault();return;}
                if(publish&&dirty&&form.dataset.published==='1'&&!confirm('Publish these changes? Students will need to complete the revised lesson again.')){event.preventDefault();return;}
                target.value=JSON.stringify(blocks.map(({notes,...rest})=>rest));
                dirty=false;
            }catch(error){event.preventDefault();alert(error.message);}
        });
        window.addEventListener('beforeunload',event=>{if(dirty){event.preventDefault();event.returnValue='';}});
        renderEditor();
    }
    const viewer=document.getElementById('ct-viewer-content');
    if(viewer){
        const complete=document.getElementById('ct-complete-btn'),hint=document.getElementById('ct-completion-hint');
        renderLesson(viewer,Array.isArray(initialBlocks)?initialBlocks:[],(n,total)=>{
            if(complete){complete.disabled=n!==total;if(hint&&total)hint.textContent=n+' of '+total+' checkpoints completed. Finish the required exercises in order to mark the tutorial complete.';}
        },viewer.dataset.completed==='1');
    }
})();
