// Local, non-destructive smoke tests against a running Tasto development server.
// npm install --no-save --package-lock=false playwright
// node tests/browser-smoke.cjs --role=admin
const { chromium } = require('playwright');
const { createInterface } = require('node:readline/promises');
const fs = require('node:fs/promises');
const path = require('node:path');

const args = process.argv.slice(2);
const option = (key, fallback) => args.find(a => a.startsWith('--'+key+'='))?.split('=').slice(1).join('=') || fallback;
const role = option('role','guest').toLowerCase();
const base = new URL(option('base','http://localhost:3000/'));
if (!['guest','admin','teacher','student'].includes(role)) throw Error('Choose --role=guest|admin|teacher|student');
if (!['localhost','127.0.0.1','[::1]'].includes(base.hostname)) throw Error('This smoke runner intentionally accepts only local test servers.');
if (!base.pathname.endsWith('/')) base.pathname += '/';
const screens = [
    { name:'desktop', width:1440,height:900 },
    { name:'laptop',width:1024,height:768 },
    { name:'mobile',width:390,height:844 }
];
const common = ['index.php','discover-courses.php'];
const account = ['manage.php','schedule.php','transactions.php','account.php','studio.php','tutorial.php','songs.php','my-songs.php','piano.php','game.php','game-history.php','rankings.php','rankings.php?game=song_rhythm','shop.php'];
const rolePages = {
    guest:[...common,'account.php?mode=login'],
    student:[...common,...account],
    teacher:[...common,...account,'teacher-availability.php'],
    admin:[...common,...account,'courses.php','course-requests.php','teacher-availability.php','admin/users.php']
};
const report = [];
const screenshots = args.includes('--screenshots');
const output = path.join(process.cwd(),'test-results','browser-smoke');
const ask = createInterface({input:process.stdin,output:process.stdout});
(async()=>{
    let browser;
    try{
        browser = await chromium.launch({channel:option('channel','chrome'),headless:false});
        const context = await browser.newContext({viewport:screens[0]});
        const page = await context.newPage();
        await page.goto(new URL('account.php?mode=login',base).href,{waitUntil:'domcontentloaded'});
        if(role!=='guest')await ask.question('Sign in manually as '+role+' in the opened browser, then press Enter here. No credentials are collected. ');
        else await page.goto(new URL('index.php',base).href,{waitUntil:'domcontentloaded'});
        const errors = [];
        page.on('pageerror',error=>errors.push(String(error.message).slice(0,500)));
        await fs.mkdir(output,{recursive:true});
        for(const screen of screens){
            await page.setViewportSize({width:screen.width,height:screen.height});
            for(const route of rolePages[role]){
                errors.length=0;
                let row={role,viewport:screen.name,route,status:null,issues:[]};
                try{
                    const response=await page.goto(new URL(route,base).href,{waitUntil:'domcontentloaded',timeout:25000});
                    row.status=response?.status()??null;
                    await page.waitForTimeout(450);
                    if(row.status===null||row.status>=400)row.issues.push('HTTP '+row.status);
                    const expected=new URL(route,base),actual=new URL(page.url());
                    if(expected.pathname!==actual.pathname)row.issues.push('Redirected to '+actual.pathname);
                    const state=await page.evaluate(()=>{
                        const root=document.documentElement;
                        const main=document.querySelector('.site-content')||document.body;
                        const body=main.innerText||'';
                        const fatal=/(?:^|\n)\s*(?:PHP )?(?:Fatal error|Parse error|Warning|Deprecated|Uncaught (?:PDOException|Error))\s*:/im.test(body);
                        const unavailable=/(?:database connection to PSM is not ready|rankings are currently unavailable|run database\/teacher_course_permissions\.sql)/i.test(body);
                        return {overflow:Math.max(0,root.scrollWidth-root.clientWidth),fatal,unavailable,title:document.title};
                    });
                    if(state.overflow>4)row.issues.push('Horizontal page overflow: '+state.overflow+'px');
                    if(state.fatal)row.issues.push('Visible PHP error or warning');
                    if(state.unavailable)row.issues.push('Visible module/database warning');
                    if(!state.title.trim())row.issues.push('Missing page title');
                    row.issues.push(...errors.map(x=>'JS: '+x));
                    if(screenshots)await page.screenshot({path:path.join(output,role+'-'+screen.name+'-'+route.replace(/[^a-z0-9_-]+/gi,'_')+'.png'),fullPage:true});
                }catch(error){row.issues.push(String(error.message).slice(0,500));}
                report.push(row);
                console.log((row.issues.length?'REVIEW':'PASS')+' '+screen.name+' '+route+(row.issues.length?' — '+row.issues.join('; '):''));
            }
        }
        const file=path.join(output,role+'-report.json');
        await fs.writeFile(file,JSON.stringify(report,null,2));
        console.log('Report: '+file+' ('+report.filter(r=>r.issues.length).length+' checks need review)');
        console.log('This is a page-load smoke test, not an end-to-end payment or scheduling test.');
    }catch(error){console.error(error.message);process.exitCode=1;}
    finally{ask.close();if(browser)await browser.close();}
})();
