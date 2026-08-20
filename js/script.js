let cart = [];
const cartModal = document.getElementById('cart-modal');
const cartItemsContainer = document.getElementById('cart-items');
const cartTotalElement = document.getElementById('cart-total');
const cartCountElement = document.getElementById('cart-count');

// Lógica de seleção de sabores (limite de 2)
const flavorCheckboxes = document.querySelectorAll('input[name="flavor"]');
flavorCheckboxes.forEach(checkbox => {
    checkbox.addEventListener('change', () => {
        const selected = document.querySelectorAll('input[name="flavor"]:checked');
        if (selected.length > 2) {
            checkbox.checked = false;
            alert("Você pode escolher no máximo 2 sabores!");
        }
    });
});

function addToCart(name, price) {
    const item = cart.find(i => i.name === name);
    if (item) {
        item.quantity++;
    } else {
        cart.push({ name, price, quantity: 1 });
    }
    updateCart();
    showCartBriefly();
}

function addPizzaWithSize(baseName, selectId) {
    const select = document.getElementById(selectId);
    const size = select.value;
    const price = parseFloat(select.options[select.selectedIndex].getAttribute('data-price'));
    const fullName = `${baseName} (${size})`;

    addToCart(fullName, price);
}

function addCustomPizza() {
    const selected = document.querySelectorAll('input[name="flavor"]:checked');
    if (selected.length === 0) {
        alert("Escolha pelo menos 1 sabor!");
        return;
    }

    const select = document.getElementById('size-custom');
    const size = select.value;
    const price = parseFloat(select.options[select.selectedIndex].getAttribute('data-price'));

    let flavors = [];
    selected.forEach(s => flavors.push(s.value));

    const name = flavors.length === 1
        ? `Pizza ${flavors[0]} (${size})`
        : `Pizza Meia ${flavors[0]} / Meia ${flavors[1]} (${size})`;

    addToCart(name, price);

    // Limpar seleção
    selected.forEach(s => s.checked = false);
}

function updateCart() {
    cartItemsContainer.innerHTML = '';
    let total = 0;
    let count = 0;

    cart.forEach(item => {
        const itemTotal = item.price * item.quantity;
        total += itemTotal;
        count += item.quantity;

        const div = document.createElement('div');
        div.className = 'cart-item';
        div.innerHTML = `
            <div style="flex:1">
                <strong>${item.name}</strong><br>
                <small>${item.quantity}x R$ ${item.price.toFixed(2)}</small>
            </div>
            <div style="display:flex; align-items:center; gap:10px;">
                <span>R$ ${itemTotal.toFixed(2)}</span>
                <button onclick="removeFromCart('${item.name}')" style="color:#e63946; border:none; background:none; cursor:pointer; font-size:1.2rem;">&times;</button>
            </div>
        `;
        cartItemsContainer.appendChild(div);
    });

    cartTotalElement.innerText = `Total: R$ ${total.toFixed(2)}`;
    cartCountElement.innerText = count;
}

function removeFromCart(name) {
    cart = cart.filter(item => item.name !== name);
    updateCart();
}

function toggleCart() {
    cartModal.style.display = cartModal.style.display === 'block' ? 'none' : 'block';
}

function showCartBriefly() {
    cartCountElement.style.transform = "scale(1.5)";
    setTimeout(() => {
        cartCountElement.style.transform = "scale(1)";
    }, 300);
}

window.onclick = function(event) {
    if (event.target == cartModal) {
        cartModal.style.display = "none";
    }
}

function checkout() {
    if (cart.length === 0) {
        alert("Seu carrinho está vazio!");
        return;
    }

    let message = "🍕 *NOVO PEDIDO - PIZZA CATEDRAL*\n\n";
    let total = 0;

    cart.forEach(item => {
        message += `• *${item.quantity}x ${item.name}*\n   R$ ${(item.price * item.quantity).toFixed(2)}\n`;
        total += item.price * item.quantity;
    });

    message += `\n💰 *TOTAL: R$ ${total.toFixed(2)}*`;
    message += `\n\n📍 *Endereço de Entrega:* \n(Digite seu endereço aqui)`;

    const encodedMessage = encodeURIComponent(message);
    const whatsappUrl = `https://wa.me/5531999999999?text=${encodedMessage}`;

    window.open(whatsappUrl, '_blank');
}
