(function(){
    'use strict';
    const ROW=23,TICK=23,MAX=256,LOW=21,HIGH=108;
    const names=['C','C#','D','D#','E','F','F#','G','G#','A','A#','B'];
    const lengths=[1,2,4,8,16],dur={1:'16',2:'8',4:'q',8:'h',16:'w'};
    const label=m=>names[m%12]+(Math.floor(m/12)-1);
    const el=(tag,cls,txt)=>{const n=document.createElement(tag);if(cls)n.className=cls;if(txt!==undefined)n.textContent=txt;return n;};
    const button=(text,fn)=>{
        const b=el('button','ct-btn');b.type='button';b.addEventListener('click',fn);
        const actions={'＋ Add note':['Add note','plus'],'Undo':['Undo','restart'],'Delete note':['Delete note','trash']};
        if(actions[text]){
            const [label,name]=actions[text],ns='http://www.w3.org/2000/svg',svg=document.createElementNS(ns,'svg'),use=document.createElementNS(ns,'use');
            svg.setAttribute('class','psm-icon');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('aria-hidden','true');svg.setAttribute('focusable','false');use.setAttribute('href','#psm-icon-'+name);svg.append(use);b.append(svg,document.createTextNode(label));
        }else b.textContent=text;
        return b;
    };
    const order=(a,b)=>a.start-b.start||a.midi-b.midi;
    function validate(notes,bars){
        if(!Number.isInteger(bars)||bars<1||bars>64||!Array.isArray(notes)||notes.length>MAX)throw Error('Use 1–64 bars and at most 256 notes.');
        const seen=new Set(),spans=new Map();
        for(const n of notes){
            if(!Number.isInteger(n.midi)||n.midi<LOW||n.midi>HIGH||!Number.isInteger(n.start)||n.start<0||!lengths.includes(n.length)||n.start+n.length>bars*16||n.start%16+n.length>16)throw Error('Notes must fit inside a single 4/4 bar.');
            const k=n.start+':'+n.length, id=k+':'+n.midi;
            if(seen.has(id))throw Error('That pitch is already present at this position.');
            seen.add(id);
            for(const [a,b] of spans.values())if(n.start<b&&n.start+n.length>a&&(n.start!==a||n.start+n.length!==b))throw Error('Overlapping notes must start and end together to form a chord.');
            spans.set(k,[n.start,n.start+n.length]);
        }
        return notes;
    }
    function fromLegacy(notes){
        const roll=[];let t=0;
        for(const n of notes){
            const len=({w:16,h:8,q:4,'8':2,'16':1})[n.duration]||4;
            if(t%16+len>16)t+=16-t%16;
            if(!n.rest)roll.push({midi:n.midi,name:n.name,start:t,length:len});
            t+=len;
        }
        return {roll,bars:Math.max(1,Math.ceil(t/16))};
    }
    function events(notes,bars){
        validate(notes,bars);
        const groups=new Map();
        [...notes].sort(order).forEach(n=>{
            const list=groups.get(n.start)||[];list.push(n);groups.set(n.start,list);
        });
        const measures=[];
        for(let b=0;b<bars;b++){
            const result=[];let t=b*16;
            while(t<(b+1)*16){
                const group=groups.get(t);
                if(group){result.push({notes:group,duration:dur[group[0].length]});t+=group[0].length;continue;}
                let gap=1;
                while(t+gap<(b+1)*16&&!groups.has(t+gap))gap++;
                // Align rests to beat boundaries where possible.
                const len=[16,8,4,2,1].find(x=>x<=gap&&t%x===0)||1;
                result.push({rest:true,duration:dur[len]});t+=len;
            }
            measures.push(result);
        }
        return measures;
    }
    function practiceSteps(notes,bars){
        return events(notes,bars).flat().filter(e=>!e.rest).map(e=>e.notes);
    }
    function render(host,notes,bars,clef){
        host.replaceChildren();
        if(!notes.length){host.append(el('p','ct-muted','Add notes to see the sheet preview.'));return;}
        const VF=window.VexFlow||window.Vex?.Flow;
        if(!VF?.Renderer){host.append(el('p','ct-score-error','Notation engine unavailable.'));return;}
        const measures=events(notes,bars),positions=[];
        let marker=null;
        for(let i=0;i<measures.length;i+=2){
            const line=measures.slice(i,i+2),paper=el('div','ct-score-line');host.append(paper);
            const widths=line.map((m,j)=>Math.max(230,m.length*45+(j===0?105:50)));
            const renderer=new VF.Renderer(paper,VF.Renderer.Backends.SVG);
            renderer.resize(widths.reduce((a,b)=>a+b,0)+24,350);
            const ctx=renderer.getContext();let x=10;
            line.forEach((measure,j)=>{
                const stave=new VF.Stave(x,145,widths[j]);
                if(j===0){stave.addClef(clef);if(i===0)stave.addTimeSignature('4/4');}
                stave.setContext(ctx).draw();
                const accidentalState=new Map();
                const ticks=measure.map(ev=>{
                    const pitches=ev.rest?[]:ev.notes.map(n=>{
                        const m=/^([A-G])(#|b)?([0-8])$/.exec(n.name||label(n.midi));
                        return {letter:m[1],acc:m[2]||'',oct:m[3]};
                    });
                    const keys=ev.rest?[clef==='bass'?'d/3':'b/4']:pitches.map(p=>p.letter.toLowerCase()+p.acc+'/'+p.oct);
                    const note=new VF.StaveNote({clef,keys,duration:ev.duration+(ev.rest?'r':'')});
                    pitches.forEach((p,k)=>{
                        const key=p.letter+p.oct,last=accidentalState.get(key)||'';
                        if(p.acc||last!==p.acc)note.addModifier(new VF.Accidental(p.acc||'n'),k);
                        accidentalState.set(key,p.acc);
                    });
                    return note;
                });
                const voice=new VF.Voice({num_beats:4,beat_value:4}).setStrict(false);voice.addTickables(ticks);
                new VF.Formatter().joinVoices([voice]).format([voice],widths[j]-(j===0?105:45));
                voice.draw(ctx,stave);
                const svg=paper.querySelector('svg');
                ticks.forEach((note,k)=>{
                    if(!measure[k].rest)positions.push({svg,x:note.getAbsoluteX()});
                });
                x+=widths[j];
            });
        }
        return function setActive(index,follow=false){
            marker?.remove();marker=null;
            const p=positions[index];
            if(!p?.svg||!Number.isFinite(p.x))return;
            marker=document.createElementNS('http://www.w3.org/2000/svg','rect');
            marker.setAttribute('x',String(Math.max(0,p.x-10)));
            marker.setAttribute('y','2');marker.setAttribute('width','33');marker.setAttribute('height','346');
            marker.setAttribute('rx','5');marker.setAttribute('fill','#7c3aed');marker.setAttribute('fill-opacity','.13');
            marker.setAttribute('pointer-events','none');marker.setAttribute('aria-hidden','true');
            p.svg.insertBefore(marker,p.svg.firstChild);
            if(follow){
                const r=marker.getBoundingClientRect(),h=host.getBoundingClientRect();
                if(r.left<h.left||r.right>h.right)host.scrollLeft+=r.left-h.left-host.clientWidth/3;
                if(r.top<h.top||r.bottom>h.bottom)host.scrollTop+=r.top-h.top;
            }
        };
    }
    async function audition(midi){
        try{const c=window.PianoCore,synth=await c?.initAudio();if(synth&&window.Tone)synth.triggerAttackRelease(c.midiName(midi),.23,Tone.now(),.65);}catch(e){}
    }
    function mount(host,block,legacy,onChange){
        const old=Array.isArray(block.roll)?{roll:block.roll,bars:block.bars}:fromLegacy(legacy);
        let notes=old.roll.map(n=>({...n})),bars=old.bars,selected=-1,drag=null,skipClick=false,undo=[];
        const tools=el('div','ct-roll-tools'),info=el('p','ct-muted','Click to draw · Drag to move · Drag right edge to resize · Right-click to delete');
        const feedback=el('p','ct-roll-feedback');feedback.setAttribute('role','status');
        const scroll=el('div','ct-roll-scroll'),layout=el('div','ct-roll-layout'),ruler=el('div','ct-roll-ruler'),corner=el('div','ct-roll-corner','Pitch'),keys=el('div','ct-roll-keys'),lanes=el('div','ct-roll-lanes');
        const sheet=el('div','ct-score-paper'),heading=el('h3','ct-roll-heading','Live music sheet');
        const field=(title,input)=>{const wrap=el('label','ct-roll-field');wrap.append(el('span','',title),input);return wrap;};
        const length=el('select','');
        [[1,'1/16'],[2,'1/8'],[4,'1/4'],[8,'1/2'],[16,'Whole']].forEach(([v,t])=>{const o=el('option','',t);o.value=v;length.append(o);});length.value='4';
        const barsInput=el('input','');barsInput.type='number';barsInput.min=1;barsInput.max=64;barsInput.value=bars;
        const pitch=el('select','');
        for(let m=HIGH;m>=LOW;m--){const o=el('option','',label(m));o.value=m;pitch.append(o);}pitch.value='60';
        const position=el('input','');position.type='number';position.min=1;position.max=bars*16;position.value=1;
        const del=button('Delete note',()=>{if(selected>=0){const next=notes.filter((_,i)=>i!==selected);commit(next,bars,-1);}});
        const undoBtn=button('Undo',()=>{if(!undo.length)return;const state=undo.pop();notes=state.notes;bars=state.bars;selected=-1;sync();draw();});
        const apply=button('Apply to selected',()=>{
            if(selected<0)return;const n={midi:Number(pitch.value),start:Number(position.value)-1,length:Number(length.value)};
            n.name=n.midi===notes[selected].midi?notes[selected].name:label(n.midi);
            const old=notes[selected];
            commit(notes.map((x,i)=>i===selected?n:(n.start===old.start&&x.start===old.start&&x.length===old.length?{...x,length:n.length}:x)),bars,selected);
        });
        function add(midi,start){
            const n={midi,start,length:Number(length.value),name:label(midi)};
            if(commit([...notes,n],bars,notes.length))audition(midi);
        }
        tools.append(field('Bars',barsInput),field('Note length',length),undoBtn,del);
        const precise=el('div','ct-roll-tools ct-roll-precise');
        precise.append(field('Pitch',pitch),field('Position (1/16 step)',position),button('＋ Add note',()=>add(Number(pitch.value),Number(position.value)-1)),apply);
        barsInput.addEventListener('change',()=>{if(!commit(notes,Number(barsInput.value),selected))barsInput.value=bars;});
        for(let m=HIGH;m>=LOW;m--){
            const key=button(label(m),()=>audition(m));key.className='ct-roll-key'+(names[m%12].includes('#')?' is-black':'');keys.append(key);
        }
        layout.append(corner,ruler,keys,lanes);scroll.append(layout);host.append(tools,info,scroll,precise,feedback,heading,sheet);
        function sync(){block.roll=notes.map(n=>({...n})).sort(order);block.bars=bars;delete block.notation;delete block.notes;onChange();}
        function commit(next,nextBars,nextSelected){
            try{validate(next,nextBars);}catch(e){feedback.textContent=e.message;feedback.dataset.state='error';draw(false);return false;}
            undo.push({notes:notes.map(n=>({...n})),bars});if(undo.length>40)undo.shift();
            notes=next;bars=nextBars;selected=nextSelected;
            if(selected>=0){const n=notes[selected];pitch.value=n.midi;position.value=n.start+1;length.value=n.length;}
            sync();draw();return true;
        }
        function select(i){selected=i;if(i>=0){const n=notes[i];pitch.value=n.midi;position.value=n.start+1;length.value=n.length;}draw();}
        function refreshScore(){
            const visible=block.show_sheet!==false;
            heading.hidden=!visible;sheet.hidden=!visible;
            if(!visible){sheet.replaceChildren();return;}
            try{render(sheet,notes,bars,block.clef==='bass'?'bass':'treble');}
            catch(e){sheet.replaceChildren(el('p','ct-score-error','Unable to render notation: '+e.message));}
        }
        function draw(updateScore=true){
            barsInput.value=bars;position.max=bars*16;if(Number(position.value)>bars*16)position.value=bars*16;
            layout.style.setProperty('--roll-width',bars*16*TICK+'px');
            ruler.replaceChildren();for(let i=0;i<bars;i++){const b=el('span','',String(i+1));b.style.left=i*16*TICK+'px';ruler.append(b);}
            lanes.replaceChildren();
            notes.forEach((n,i)=>{
                const b=el('button','ct-roll-note'+(i===selected?' is-selected':''),n.name||label(n.midi));
                b.type='button';b.dataset.index=i;b.title=(n.name||label(n.midi))+' · step '+(n.start+1);
                b.setAttribute('aria-label',b.title);b.setAttribute('aria-pressed',String(i===selected));
                b.style.left=n.start*TICK+'px';b.style.top=(HIGH-n.midi)*ROW+1+'px';b.style.width=n.length*TICK-2+'px';
                b.append(el('span','ct-roll-edge'));lanes.append(b);
                b.addEventListener('click',e=>{e.stopPropagation();if(skipClick){skipClick=false;return;}select(i);audition(n.midi);});
                b.addEventListener('keydown',e=>{if(e.key==='Delete'||e.key==='Backspace'){e.preventDefault();commit(notes.filter((_,j)=>i!==j),bars,-1);}});
            });
            del.disabled=selected<0;apply.disabled=selected<0;undoBtn.disabled=!undo.length;
            if(updateScore){
                feedback.textContent=notes.length+' notes · '+bars+' bar(s)';feedback.dataset.state='';
                refreshScore();
            }
        }
        lanes.addEventListener('pointerdown',e=>{
            skipClick=false;
            const b=e.target.closest('.ct-roll-note');if(!b||e.button!==0)return;
            const i=Number(b.dataset.index);drag={i,b,old:{...notes[i]},x:e.clientX,y:e.clientY,resize:e.target.classList.contains('ct-roll-edge'),moved:false};
            b.setPointerCapture(e.pointerId);
        });
        lanes.addEventListener('pointermove',e=>{
            if(!drag)return;const d=drag,dx=e.clientX-d.x,dy=e.clientY-d.y;
            if(!d.moved&&Math.abs(dx)+Math.abs(dy)<4)return;d.moved=true;
            const next={...d.old};
            if(d.resize){
                const target=d.old.length+dx/TICK;
                next.length=lengths.reduce((best,x)=>Math.abs(x-target)<Math.abs(best-target)?x:best,4);
            }else{
                next.start=Math.max(0,Math.min(bars*16-next.length,d.old.start+Math.round(dx/TICK)));
                next.midi=Math.max(LOW,Math.min(HIGH,d.old.midi-Math.round(dy/ROW)));
                if(next.midi!==d.old.midi)next.name=label(next.midi);
            }
            d.next=next;d.b.style.left=next.start*TICK+'px';d.b.style.top=(HIGH-next.midi)*ROW+1+'px';d.b.style.width=next.length*TICK-2+'px';
        });
        lanes.addEventListener('pointerup',()=>{
            if(!drag)return;const d=drag;drag=null;
            if(d.moved){skipClick=true;if(commit(notes.map((n,i)=>i===d.i?d.next:(d.resize&&n.start===d.old.start&&n.length===d.old.length?{...n,length:d.next.length}:n)),bars,d.i))audition(d.next.midi);}
        });
        function cancel(){if(drag){drag=null;draw(false);}}
        lanes.addEventListener('pointercancel',cancel);lanes.addEventListener('lostpointercapture',cancel);
        lanes.addEventListener('click',e=>{
            if(skipClick){skipClick=false;return;}if(e.target.closest('.ct-roll-note'))return;
            const r=lanes.getBoundingClientRect();add(HIGH-Math.floor((e.clientY-r.top)/ROW),Math.floor((e.clientX-r.left)/TICK));
        });
        lanes.addEventListener('contextmenu',e=>{const b=e.target.closest('.ct-roll-note');if(!b)return;e.preventDefault();commit(notes.filter((_,i)=>i!==Number(b.dataset.index)),bars,-1);});
        draw();
        const mid=notes.length?notes[0].midi:60;
        scroll.scrollTop=Math.max(0,(HIGH-mid)*ROW-90);
        return refreshScore;
    }
    window.TutorialScore={validate,fromLegacy,events,practiceSteps,render,mount};
})();
