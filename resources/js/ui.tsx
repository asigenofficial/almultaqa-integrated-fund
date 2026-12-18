import { useEffect, useRef, type ReactNode } from 'react';
import { X, LoaderCircle, AlertCircle, Inbox } from 'lucide-react';
import { labels } from './schema';
export function Badge({value}:{value:unknown}) { const key=String(value || ''); return <span className={'badge badge-'+key}><i/>{labels[key] || key || '—'}</span>; }
export function Busy({text='جارٍ تحميل البيانات…'}:{text?:string}) { return <div className="loading" role="status"><LoaderCircle className="spin" size={24}/><span>{text}</span></div>; }
export function ErrorBox({message,retry}:{message:string,retry?:()=>void}) { return <div className="error-box" role="alert"><AlertCircle size={20}/><span>{message}</span>{retry&&<button className="text-button" onClick={retry}>إعادة المحاولة</button>}</div>; }
export function Empty({title='لا توجد سجلات بعد',description='ستظهر البيانات هنا عند إضافتها.',action}:{title?:string,description?:string,action?:ReactNode}) { return <div className="empty"><span className="empty-icon"><Inbox size={30}/></span><h3>{title}</h3><p>{description}</p>{action}</div>; }
export function WhatsAppIcon({size=24}:{size?:number}) {
 return <svg width={size} height={size} viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M12.04 2C6.58 2 2.13 6.45 2.13 11.91c0 1.75.46 3.45 1.32 4.95L2.05 22l5.25-1.38c1.45.79 3.08 1.21 4.74 1.21 5.46 0 9.91-4.45 9.91-9.91C21.95 6.45 17.5 2 12.04 2Zm5.78 14.07c-.24.68-1.41 1.3-1.95 1.38-.5.08-1.13.11-1.82-.11-.42-.13-.96-.31-1.65-.61-2.9-1.25-4.79-4.18-4.93-4.37-.14-.19-1.18-1.57-1.18-2.99 0-1.42.74-2.12 1.01-2.41.26-.29.58-.36.77-.36.19 0 .39 0 .56.01.18.01.42-.07.66.5.24.58.82 2.01.89 2.16.07.15.12.32.02.51-.1.19-.15.32-.29.49-.14.17-.31.38-.44.51-.15.15-.3.31-.13.6.17.29.76 1.25 1.63 2.03 1.12 1 2.06 1.31 2.35 1.46.29.15.46.12.63-.07.17-.19.72-.84.91-1.13.19-.29.39-.24.65-.14.26.1 1.68.79 1.97.94.29.15.48.22.55.34.07.12.07.7-.17 1.38Z"/></svg>;
}
export function Dialog({title,subtitle,children,onClose,footer,wide=false,busy=false}:{title:string,subtitle?:string,children:ReactNode,onClose:()=>void,footer?:ReactNode,wide?:boolean,busy?:boolean}) {
 const ref=useRef<HTMLDialogElement>(null);
 useEffect(()=>{ref.current?.showModal(); const old=document.body.style.overflow;document.body.style.overflow='hidden'; return()=>{document.body.style.overflow=old;};},[]);
 return <dialog ref={ref} className={'drawer '+(wide?'drawer-wide':'')} onCancel={e=>{e.preventDefault();if(!busy)onClose();}} onClick={e=>{if(e.target===ref.current&&!busy)onClose();}} aria-label={title}>
 <div className="drawer-inner"><header className="drawer-header"><div><span className="eyebrow">لوحة إدارة الصندوق</span><h2>{title}</h2>{subtitle&&<p>{subtitle}</p>}</div><button className="icon-button" disabled={busy} onClick={onClose} aria-label="إغلاق"><X size={21}/></button></header><div className="drawer-body">{children}</div>{footer&&<footer className="drawer-footer">{footer}</footer>}</div></dialog>;
}
