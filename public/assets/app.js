document.querySelector('.menu')?.addEventListener('click',()=>document.querySelector('header')?.classList.toggle('nav-open'));
document.querySelectorAll('form[data-confirm]').forEach(form=>form.addEventListener('submit',event=>{if(!confirm(form.dataset.confirm||'Are you sure?'))event.preventDefault()}));
const input=document.querySelector('#media-input');
input?.addEventListener('change',()=>{const preview=document.querySelector('#media-preview');if(!preview)return;preview.innerHTML='';[...input.files].forEach(file=>{const item=document.createElement('span');item.className='preview-item';if(file.type.startsWith('image/')){const image=document.createElement('img');image.src=URL.createObjectURL(file);image.onload=()=>URL.revokeObjectURL(image.src);item.append(image)}item.append(document.createTextNode(file.name));preview.append(item)})});
const grid=document.querySelector('#document-grid');
if(grid){const mode=localStorage.getItem('home-history-doc-view');if(mode==='list')grid.classList.add('list');document.querySelector('#view-toggle')?.addEventListener('click',()=>{grid.classList.toggle('list');localStorage.setItem('home-history-doc-view',grid.classList.contains('list')?'list':'grid')})}

