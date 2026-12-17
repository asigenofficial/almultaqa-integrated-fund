import { useEffect, useRef, type ReactNode } from 'react';
import { X, LoaderCircle, AlertCircle, Inbox } from 'lucide-react';
import { labels } from './schema';
export function Badge({value}:{value:unknown}) { const key=String(value || ''); return <span className={'badge badge-'+key}><i/>{labels[key] || key || '—'}</span>; }
export function Busy({text='جارٍ تحميل البيانات…'}:{text?:string}) { return <div className="loading" role="status"><LoaderCircle className="spin" size={24}/><span>{text}</span></div>; }
export function ErrorBox({message,retry}:{message:string,retry?:()=>void}) { return <div className="error-box" role="alert"><AlertCircle size={20}/><span>{message}</span>{retry&&<button className="text-button" onClick={retry}>إعادة المحاولة</button>}</div>; }
export function Empty({title='لا توجد سجلات بعد',description='ستظهر البيانات هنا عند إضافتها.',action}:{title?:string,description?:string,action?:ReactNode}) { return <div className="empty"><span className="empty-icon"><Inbox size={30}/></span><h3>{title}</h3><p>{description}</p>{action}</div>; }
export function Dialog({title,subtitle,children,onClose,footer,wide=false,busy=false}:{title:string,subtitle?:string,children:ReactNode,onClose:()=>void,footer?:ReactNode,wide?:boolean,busy?:boolean}) {
 const ref=useRef<HTMLDialogElement>(null);
 useEffect(()=>{ref.current?.showModal(); const old=document.body.style.overflow;document.body.style.overflow='hidden'; return()=>{document.body.style.overflow=old;};},[]);
 return <dialog ref={ref} className={'drawer '+(wide?'drawer-wide':'')} onCancel={e=>{e.preventDefault();if(!busy)onClose();}} onClick={e=>{if(e.target===ref.current&&!busy)onClose();}} aria-label={title}>
 <div className="drawer-inner"><header className="drawer-header"><div><span className="eyebrow">لوحة إدارة الصندوق</span><h2>{title}</h2>{subtitle&&<p>{subtitle}</p>}</div><button className="icon-button" disabled={busy} onClick={onClose} aria-label="إغلاق"><X size={21}/></button></header><div className="drawer-body">{children}</div>{footer&&<footer className="drawer-footer">{footer}</footer>}</div></dialog>;
}
