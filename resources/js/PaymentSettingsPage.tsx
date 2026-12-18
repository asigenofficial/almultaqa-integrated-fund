import {useEffect,useState,type FormEvent} from 'react';
import {Save,LoaderCircle,KeyRound,Link2,Copy,Check} from 'lucide-react';
import {api,send,type Data} from './api';
import {Busy,ErrorBox} from './ui';
const secrets:[string,string][]=[['moyasar_secret_key','مفتاح ميسر السري (sk_test_…)'],['tuwaiq_publishable_key','طويق باي: المفتاح العام (Publishable Key)'],['tuwaiq_secret_key','طويق باي: المفتاح السري (Secret Key)'],['tuwaiq_webhook_secret','طويق باي: سر الـ Webhook (Webhook Secret)']];
export function PaymentSettingsPage({notify}:{notify:(text:string)=>void}){
 const [data,setData]=useState<Data|null>(null),[form,setForm]=useState<Data>({}),[busy,setBusy]=useState(false),[error,setError]=useState(''),[copied,setCopied]=useState(false);
 const load=()=>{setError('');api('finance/settings').then(r=>{setData(r);setForm({provider:r.settings.provider,mode:r.settings.mode,public_base_url:r.settings.public_base_url,tuwaiq_api_base_url:r.settings.tuwaiq_api_base_url});}).catch(e=>setError(e.message));};
 useEffect(load,[]);
 const set=(k:string,v:unknown)=>setForm(f=>({...f,[k]:v}));
 async function save(e:FormEvent){e.preventDefault();setBusy(true);setError('');try{const r=await send('finance/settings','PUT',form);setData(r);setForm(f=>Object.fromEntries(Object.entries(f).filter(([k])=>!secrets.some(s=>s[0]===k||'clear_'+s[0]===k))));notify(r.message);}catch(e){setError((e as Error).message);}finally{setBusy(false);}}
 async function copy(){await navigator.clipboard?.writeText(data?.webhook_url||'');setCopied(true);setTimeout(()=>setCopied(false),2000);}
 return <><div className="page-heading"><div><span className="eyebrow">إدارة العطاء / الدفع</span><h1>إعدادات بوابة الدفع</h1><p>أدخل بيانات الربط من لوحة التحكم. تُحفظ المفاتيح مشفّرة ولا تُعرض مجددًا.</p></div><button form="payment-settings" className="button primary" disabled={busy||!data}>{busy?<LoaderCircle size={18} className="spin"/>:<Save size={18}/>}حفظ الإعدادات</button></div>
 {error&&<ErrorBox message={error} retry={load}/>}
 {!data?<Busy/>:<form id="payment-settings" onSubmit={save}>
  <section className="panel editor-section"><header className="panel-heading"><div className="section-label"><Link2 size={20}/><div><h2>البوابة والبيئة</h2><p>اختر البوابة المفعّلة ووضع التشغيل.</p></div></div></header><div className="form-grid">
   <div className="field"><label htmlFor="provider">البوابة</label><select id="provider" value={form.provider||'moyasar'} disabled={busy} onChange={e=>set('provider',e.target.value)}><option value="moyasar">ميسر (Moyasar)</option><option value="tuwaiq">طويق باي (Tuwaiq Pay)</option></select></div>
   <div className="field"><label htmlFor="mode">الوضع</label><select id="mode" value={form.mode||'test'} disabled={busy} onChange={e=>set('mode',e.target.value)}><option value="test">تجريبي</option><option value="live">فعلي</option></select></div>
   <div className="field field-wide"><label htmlFor="public_base_url">عنوان الموقع العام (HTTPS)</label><input id="public_base_url" dir="ltr" placeholder="https://example.com" disabled={busy} value={form.public_base_url||''} onChange={e=>set('public_base_url',e.target.value)}/></div>
   <div className="field field-wide"><label htmlFor="tuwaiq_api_base_url">طويق باي: عنوان الـ API الأساسي</label><input id="tuwaiq_api_base_url" dir="ltr" placeholder="https://…" disabled={busy} value={form.tuwaiq_api_base_url||''} onChange={e=>set('tuwaiq_api_base_url',e.target.value)}/></div>
  </div></section>
  <section className="panel editor-section"><header className="panel-heading"><div className="section-label"><KeyRound size={20}/><div><h2>مفاتيح الربط</h2><p>اترك الحقل فارغًا للإبقاء على القيمة المحفوظة.</p></div></div></header><div className="form-grid">
   {secrets.map(([key,label])=><div className="field field-wide" key={key}><label htmlFor={key}>{label}</label><input id={key} type="password" dir="ltr" autoComplete="off" disabled={busy} placeholder={data.settings['has_'+key]?'محفوظ '+data.settings[key+'_hint']:'غير مضبوط'} value={form[key]||''} onChange={e=>set(key,e.target.value)}/>{data.settings['has_'+key]&&<label className="switch-row"><input type="checkbox" checked={Boolean(form['clear_'+key])} onChange={e=>set('clear_'+key,e.target.checked)}/>حذف القيمة المحفوظة عند الحفظ</label>}</div>)}
  </div></section>
  <section className="panel editor-section"><header className="panel-heading"><div className="section-label"><Link2 size={20}/><div><h2>رابط الـ Webhook</h2><p>انسخه إلى لوحة مزوّد الدفع.</p></div></div></header><div className="form-grid"><div className="field field-wide"><div className="inline-control"><input readOnly dir="ltr" value={data.webhook_url}/><button type="button" className="button secondary small" onClick={copy}>{copied?<Check size={16}/>:<Copy size={16}/>}{copied?'تم النسخ':'نسخ'}</button></div><p className="help-text">البوابة المفعّلة حاليًا للدفع الإلكتروني هي ميسر فقط. ربط طويق باي يُفعَّل بعد إضافة اتصاله البرمجي، وتبقى بياناته محفوظة هنا إلى حينها.</p></div></div></section>
 </form>}</>;
}
