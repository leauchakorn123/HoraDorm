// สร้างไฟล์ PDF ในเบราว์เซอร์ ใช้ภาพของหน้ากระดาษเพื่อให้สระและวรรณยุกต์ไทยตรงทุกเครื่อง

// รวม canvas แต่ละใบเป็น PDF ขนาด A4 ใบละหน้า
async function pagesToPdf(canvases) {
    const objects = [
        ['<< /Type /Catalog /Pages 2 0 R >>'],
        [`<< /Type /Pages /Kids [${canvases.map((_, i) => `${3 + i * 3} 0 R`).join(' ')}] /Count ${canvases.length} >>`],
    ];
    const content = 'q 595.28 0 0 841.89 0 0 cm /Page Do Q';
    for (const canvas of canvases) {
        const id = objects.length + 1;
        const blob = await new Promise(done => canvas.toBlob(done, 'image/jpeg', 0.92));
        const image = new Uint8Array(await blob.arrayBuffer());
        objects.push(
            [`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595.28 841.89] /Resources << /XObject << /Page ${id + 1} 0 R >> >> /Contents ${id + 2} 0 R >>`],
            [`<< /Type /XObject /Subtype /Image /Width ${canvas.width} /Height ${canvas.height} /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ${image.length} >>\nstream\n`, image, '\nendstream'],
            [`<< /Length ${content.length} >>\nstream\n${content}\nendstream`],
        );
    }
    const parts = [], offsets = [];
    let size = 0;
    const add = part => { parts.push(part); size += part.length; };
    add('%PDF-1.4\n');
    objects.forEach((object, i) => {
        offsets.push(size);
        add(`${i + 1} 0 obj\n`);
        object.forEach(add);
        add('\nendobj\n');
    });
    const start = size;
    add(`xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${offsets.map(o => String(o).padStart(10, '0') + ' 00000 n \n').join('')}trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${start}\n%%EOF`);
    return new Blob(parts, { type: 'application/pdf' });
}

// วาดสัญญา (.paper) ลง canvas ทีละหน้า โดยให้เบราว์เซอร์จัดบรรทัดบนกระดาษ A4 จำลองก่อน แล้ววาดตามตำแหน่งนั้น
async function drawContract(paper) {
    const MM = 96 / 25.4, LEFT = 18 * MM, TOP = 20 * MM, HEIGHT = 257 * MM, SCALE = 2;
    const sheet = paper.cloneNode(true);
    sheet.classList.add('sheet');
    sheet.setAttribute('aria-hidden', 'true');
    document.body.append(sheet);
    try {
        const load = font => document.fonts.load(`${font} 16px Sarabun`, 'กขA1');
        await Promise.race([Promise.allSettled([load('400'), load('700'), load('italic 700')]), new Promise(done => setTimeout(done, 4000))]);
        await Promise.all([...sheet.querySelectorAll('img')].map(img => img.decode()));

        const origin = sheet.getBoundingClientRect();
        const place = rect => ({ x: rect.left - origin.left, y: rect.top - origin.top, w: rect.width, h: rect.height });
        const pen = document.createElement('canvas').getContext('2d');
        const items = [];

        // ข้อความ แยกเป็นบรรทัดตามที่แสดงจริง
        const letters = text => window.Intl && Intl.Segmenter ? [...new Intl.Segmenter('th').segment(text)].map(s => s.segment) : text.match(/[^\u0E31\u0E34-\u0E3A\u0E47-\u0E4E][\u0E31\u0E34-\u0E3A\u0E47-\u0E4E]*|./gsu) || [];
        const walker = document.createTreeWalker(sheet, NodeFilter.SHOW_TEXT), range = document.createRange();
        while (walker.nextNode()) {
            const node = walker.currentNode, style = getComputedStyle(node.parentElement);
            const font = `${style.fontStyle} ${style.fontWeight} ${style.fontSize} ${style.fontFamily}`;
            let at = 0, run = null;
            for (const letter of letters(node.data)) {
                range.setStart(node, at);
                range.setEnd(node, at += letter.length);
                const rect = range.getClientRects()[0];
                if (!rect || !rect.width || letter === '\n') continue;
                const box = place(rect);
                if (run && Math.abs(run.y - box.y) < 3) run.text += /\s/.test(letter) ? ' ' : letter;
                else items.push(run = { ...box, font, text: /\s/.test(letter) ? ' ' : letter });
            }
        }
        for (const box of sheet.querySelectorAll('.blank:not(.more), .signed')) items.push({ ...place(box.getBoundingClientRect()), line: true });
        for (const img of sheet.querySelectorAll('img')) items.push({ ...place(img.getBoundingClientRect()), img });

        // แบ่งหน้า: ไม่ตัดกลางย่อหน้า ยกเว้นข้อความยาวที่พิมพ์เพิ่มเอง ตัดตามบรรทัด
        const pieces = [];
        for (const block of sheet.children) {
            const box = place(block.getBoundingClientRect());
            if (!box.h) continue;
            if (box.h <= HEIGHT && !block.matches('.more')) pieces.push(box);
            else pieces.push(...items.filter(i => i.text && i.y >= box.y - 1 && i.y < box.y + box.h).sort((a, b) => a.y - b.y));
        }
        const starts = [0];
        for (const piece of pieces) if (piece.y + piece.h - starts.at(-1) > HEIGHT) starts.push(piece.y);

        return starts.map((start, i) => {
            const canvas = document.createElement('canvas');
            canvas.width = 1654;
            canvas.height = 2339;
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.scale(SCALE * 827 / (210 * MM), SCALE * 827 / (210 * MM));
            ctx.fillStyle = ctx.strokeStyle = '#111';
            ctx.font = 'italic 700 13.3px Sarabun, sans-serif';
            ctx.textAlign = 'right';
            ctx.fillText(`หน้า ${i + 1} จาก ${starts.length}`, 210 * MM - LEFT, 12 * MM);
            ctx.textAlign = 'left';
            for (const item of items) {
                const middle = item.y + item.h / 2;
                if (middle < start || middle >= (starts[i + 1] ?? Infinity)) continue;
                const x = LEFT + item.x, y = TOP + item.y - start;
                if (item.text) {
                    ctx.font = item.font;
                    const m = ctx.measureText(item.text);
                    ctx.fillText(item.text, x, y + (item.h + m.fontBoundingBoxAscent - m.fontBoundingBoxDescent) / 2);
                } else if (item.img) {
                    const fit = Math.min(item.w / item.img.naturalWidth, item.h / item.img.naturalHeight);
                    const w = item.img.naturalWidth * fit, h = item.img.naturalHeight * fit;
                    ctx.drawImage(item.img, x + (item.w - w) / 2, y + item.h - h, w, h);
                } else {
                    ctx.lineWidth = 1;
                    ctx.setLineDash([1.5, 2]);
                    ctx.beginPath();
                    ctx.moveTo(x, y + item.h - 0.5);
                    ctx.lineTo(x + item.w, y + item.h - 0.5);
                    ctx.stroke();
                }
            }
            return canvas;
        });
    } finally {
        sheet.remove();
    }
}
